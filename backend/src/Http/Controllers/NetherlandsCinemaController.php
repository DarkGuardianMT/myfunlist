<?php

declare(strict_types=1);

namespace MyFunList\Http\Controllers;

use Closure;
use MyFunList\Http\JsonResponse;
use MyFunList\Infrastructure\DatabaseUnavailable;
use MyFunList\Provider\ProviderException;
use MyFunList\RateLimit\RateLimitExceeded;
use MyFunList\RateLimit\RateLimitUnavailable;

final class NetherlandsCinemaController
{
    private const FRESH_SECONDS = 86400;
    private const MAX_AGE_SECONDS = 172800;
    private const RETRY_SECONDS = 900;
    private const MAX_BYTES = 262144;
    private const HEADERS = ['Cache-Control' => 'no-store'];

    public function __construct(
        private readonly string $directory,
        private readonly Closure $load,
        private readonly ?Closure $clock = null,
    ) {
    }

    public function __invoke(): JsonResponse
    {
        if ($this->directory === '') {
            return JsonResponse::error(404, 'not_found', 'Collection not found.', self::HEADERS);
        }
        $directory = realpath($this->directory);
        if ($directory === false || !is_dir($directory) || self::insideWebRoot($directory)) {
            return self::unavailable();
        }
        $path = $directory . DIRECTORY_SEPARATOR . 'tmdb-now-playing-nl-en-us-1-v1';
        $state = self::read($path);
        if ($state === null) return self::unavailable();
        if ($this->waiting($state)) return $this->response($state);

        // Houd het lockbestand vast bij vervanging van de cache. Andere workers lezen meteen de laatste kopie.
        $lock = @fopen($path . '.lock', 'c');
        if ($lock === false) return $this->response($state);
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) return $this->response($state, 5);
            $state = self::read($path);
            if ($state === null) return self::unavailable();
            if ($this->waiting($state)) return $this->response($state);

            // Reserveer de wachttijd vóór de externe call, ook als de worker voortijdig stopt.
            $state['retryAt'] = $this->now() + self::RETRY_SECONDS;
            if (!self::write($path, $state)) return $this->response($state);

            try {
                $snapshot = ($this->load)();
                $updated = ['snapshot' => $snapshot, 'checkedAt' => $this->now(), 'retryAt' => 0];
                if (self::write($path, $updated)) $state = $updated;
            } catch (ProviderException | RateLimitExceeded | RateLimitUnavailable | DatabaseUnavailable $error) {
                $now = $this->now();
                $delay = max(self::RETRY_SECONDS, $error->retryAfter ?? 0);
                $state['retryAt'] = $now + min($delay, PHP_INT_MAX - $now);
                self::write($path, $state);
            }
            return $this->response($state);
        } finally {
            fclose($lock);
        }
    }

    private function waiting(array $state): bool
    {
        $now = $this->now();
        return ($state['snapshot'] !== null && $now - $state['checkedAt'] < self::FRESH_SECONDS)
            || $state['retryAt'] > $now;
    }

    private function response(array $state, int $minimumRetry = 0): JsonResponse
    {
        $now = $this->now();
        $age = $now - $state['checkedAt'];
        if ($state['snapshot'] === null || $age >= self::MAX_AGE_SECONDS) {
            return self::unavailable(max($minimumRetry, $state['retryAt'] - $now));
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
        if ($json === false || strlen($json) > self::MAX_BYTES) return null;
        $state = json_decode($json, true);
        if (!is_int($state['checkedAt'] ?? null) || $state['checkedAt'] < 0
            || !is_int($state['retryAt'] ?? null) || $state['retryAt'] < 0 || !array_key_exists('snapshot', $state)) {
            return null;
        }
        $snapshot = $state['snapshot'];
        if ($snapshot !== null && (!is_array($snapshot['items'] ?? null) || !array_is_list($snapshot['items']))) return null;
        return $state;
    }

    private static function write(string $path, array $state): bool
    {
        $json = json_encode($state, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
        if ($json === false || strlen($json) > self::MAX_BYTES) return false;
        // Eén tijdelijk bestand per sleutel, uitsluitend beschreven onder het lock.
        $temp = $path . '.tmp';
        return @file_put_contents($temp, $json) === strlen($json) && @rename($temp, $path);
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
