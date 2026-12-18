<?php

declare(strict_types=1);

namespace MyFunList\Http\Controllers;

use Closure;
use MyFunList\Http\JsonResponse;
use MyFunList\Infrastructure\DatabaseUnavailable;
use MyFunList\Provider\ProviderException;
use MyFunList\RateLimit\RateLimitExceeded;
use MyFunList\RateLimit\RateLimitUnavailable;
use Throwable;

final class NetherlandsCinemaController
{
    private const FRESH_SECONDS = 86400;
    private const MAX_AGE_SECONDS = 172800;
    private const RETRY_SECONDS = 900;
    private const REFRESH_PAUSED = PHP_INT_MAX;
    private const MAX_BYTES = 262144;
    private const HEADERS = ['Cache-Control' => 'no-store'];

    public function __construct(
        private readonly string $directory,
        private readonly Closure $load,
        private readonly ?Closure $clock = null,
        private readonly ?Closure $checkRefreshIp = null,
    ) {
    }

    public function __invoke(): JsonResponse
    {
        if ($this->directory === '') {
            return JsonResponse::error(404, 'not_found', 'Collection not found.', self::HEADERS);
        }
        $directory = realpath($this->directory);
        if ($directory === false || !is_dir($directory) || self::insideWebRoot($directory)) {
            self::diagnostic('invalid_directory');
            return self::unavailable();
        }
        $path = $directory . DIRECTORY_SEPARATOR . 'tmdb-now-playing-nl-en-us-1-v1';
        $state = self::read($path);
        if ($state === null) return self::unavailable();
        if ($this->waiting($state)) return $this->response($state);

        // Houd het lockbestand vast bij vervanging van de cache. Andere workers lezen meteen de laatste kopie.
        $lock = @fopen($path . '.lock', 'c');
        if ($lock === false) {
            self::diagnostic('lock_open_failed');
            return $this->response($state);
        }
        try {
            if (!@flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
                if (!$wouldBlock) self::diagnostic('lock_acquire_failed');
                return $this->response($state, 5);
            }
            $state = self::read($path);
            if ($state === null) return self::unavailable();
            if ($this->waiting($state)) return $this->response($state);

            try {
                $retry = $this->checkRefreshIp?->__invoke();
            } catch (RateLimitUnavailable) {
                self::diagnostic('admission_unavailable');
                return $this->cooldown($path, $state, 0);
            }
            if ($retry !== null) return $this->response($state, $retry);

            // Pauzeer tot de uitkomst is opgeslagen. Bij een onderbreking mag een onbekende Retry-After niet vervallen.
            $reserved = ['retryAt' => self::REFRESH_PAUSED] + $state;
            if (!self::write($path, $reserved, 'reservation_write_failed')) return $this->response($state);

            try {
                $snapshot = ($this->load)();
            } catch (RateLimitExceeded $error) {
                if ($error->providerWideRetryAfter === 0) {
                    // Het venster geldt alleen voor deze aanvrager of voor gasten. Er is geen providerverzoek gestart.
                    $restored = self::write($path, $state, 'reservation_restore_failed');
                    return $this->response($restored ? $state : $reserved, $error->retryAfter);
                }
                return $this->cooldown($path, $reserved, $error->providerWideRetryAfter);
            } catch (ProviderException $error) {
                return $this->cooldown($path, $reserved, $error->retryAfter);
            } catch (RateLimitUnavailable | DatabaseUnavailable) {
                self::diagnostic('admission_unavailable');
                return $this->cooldown($path, $reserved, 0);
            } catch (Throwable $error) {
                self::diagnostic('unexpected_refresh_failure');
                $this->cooldown($path, $reserved, 0);
                throw $error;
            }
            $updated = ['snapshot' => $snapshot, 'checkedAt' => $this->now(), 'retryAt' => 0];
            return $this->response(self::write($path, $updated, 'snapshot_write_failed') ? $updated : $reserved);
        } finally {
            fclose($lock);
        }
    }

    private function cooldown(string $path, array $previous, int $retryAfter): JsonResponse
    {
        $now = $this->now();
        $delay = max(self::RETRY_SECONDS, $retryAfter);
        if ($delay >= self::REFRESH_PAUSED - $now) {
            self::diagnostic('retry_after_out_of_range');
            return $this->response($previous);
        }
        $state = ['retryAt' => $now + $delay] + $previous;
        return $this->response(self::write($path, $state, 'cooldown_write_failed') ? $state : $previous);
    }

    private function waiting(array $state): bool
    {
        $now = $this->now();
        return ($state['snapshot'] !== null && $now - $state['checkedAt'] < self::FRESH_SECONDS)
            || $state['retryAt'] === self::REFRESH_PAUSED || $state['retryAt'] > $now;
    }

    private function response(array $state, int $minimumRetry = 0): JsonResponse
    {
        $now = $this->now();
        $age = $now - $state['checkedAt'];
        if ($state['snapshot'] === null || $age >= self::MAX_AGE_SECONDS) {
            $wait = $state['retryAt'] === self::REFRESH_PAUSED ? 0 : $state['retryAt'] - $now;
            return self::unavailable(max($minimumRetry, $wait));
        }
        return JsonResponse::data([
            'source' => 'tmdb', 'region' => 'NL', 'checkedAt' => gmdate(DATE_ATOM, $state['checkedAt']),
            'stale' => $age >= self::FRESH_SECONDS, ...$state['snapshot'],
        ], headers: self::HEADERS);
    }

    private static function unavailable(int $retryAfter = 0): JsonResponse
    {
        $headers = self::HEADERS;
        if ($retryAfter > 0) $headers['Retry-After'] = (string) $retryAfter;
        return JsonResponse::error(503, 'collection_unavailable', 'The cinema list is temporarily unavailable.', $headers);
    }

    private static function read(string $path): ?array
    {
        clearstatcache(true, $path);
        if (!file_exists($path)) return ['snapshot' => null, 'checkedAt' => 0, 'retryAt' => 0];
        $json = @file_get_contents($path, length: self::MAX_BYTES + 1);
        if ($json === false) {
            self::diagnostic('cache_read_failed');
            return null;
        }
        if (strlen($json) > self::MAX_BYTES) return self::invalidCache();
        $state = json_decode($json, true);
        if (!is_int($state['checkedAt'] ?? null) || $state['checkedAt'] < 0
            || !is_int($state['retryAt'] ?? null) || $state['retryAt'] < 0 || !array_key_exists('snapshot', $state)) {
            return self::invalidCache();
        }
        $snapshot = $state['snapshot'];
        if ($snapshot !== null && (!is_array($snapshot['items'] ?? null) || !array_is_list($snapshot['items']))) {
            return self::invalidCache();
        }
        return $state;
    }

    private static function invalidCache(): null
    {
        self::diagnostic('cache_invalid');
        return null;
    }

    private static function write(string $path, array $state, string $failure): bool
    {
        $json = json_encode($state, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
        // Eén tijdelijk bestand per sleutel, uitsluitend beschreven onder het lock.
        $temp = $path . '.tmp';
        if ($json !== false && strlen($json) <= self::MAX_BYTES
            && @file_put_contents($temp, $json) === strlen($json) && @rename($temp, $path)) return true;
        self::diagnostic($failure);
        return false;
    }

    private static function diagnostic(string $event): void
    {
        error_log('Netherlands cinema cache: ' . $event);
    }

    private static function insideWebRoot(string $directory): bool
    {
        foreach ([dirname(__DIR__, 3) . '/public', $_SERVER['DOCUMENT_ROOT'] ?? ''] as $candidate) {
            $root = $candidate === '' ? false : realpath($candidate);
            if ($root === false) continue;
            $path = strtolower($directory . DIRECTORY_SEPARATOR);
            if (str_starts_with($path, strtolower(rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR))) return true;
        }
        return false;
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }
}
