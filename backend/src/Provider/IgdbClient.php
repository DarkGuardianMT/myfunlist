<?php

declare(strict_types=1);

namespace MyFunList\Provider;

use Closure;
use MyFunList\RateLimit\RateLimitExceeded;
use MyFunList\RateLimit\RateLimitUnavailable;

final class IgdbClient
{
    public function __construct(
        private readonly IgdbTransport $http,
        private readonly string $directory,
        private readonly string $environment,
        private readonly string $clientId,
        #[\SensitiveParameter] private readonly string $secret,
        private readonly ?Closure $clockMs = null,
    ) {
    }

    public function games(string $query, bool $retryUnauthorized = true): array
    {
        $deadline = hrtime(true) + 8_000_000_000;
        $path = $this->statePath();
        if (is_link($path . '.lock')) throw self::unavailable();
        $lock = @fopen($path . '.lock', 'c');
        if (!$lock) throw self::unavailable();
        try {
            // Eén stabiel lock per applicatie, ook tijdens tokenvernieuwing en een eventuele tweede poging.
            if (!@flock($lock, LOCK_EX | LOCK_NB)) throw self::unavailable(1);
            $state = $this->read($path);
            $now = $this->now();
            if ($state['until'] > $now) throw self::unavailable((int) ceil(($state['until'] - $now) / 1000));
            $state['finished'] = array_values(array_filter($state['finished'], static fn ($at) => $at > $now - 1000));
            if (count($state['finished']) >= 4) throw self::unavailable(1);

            // Bij een onderbroken worker of mislukte eindopslag is de uitkomst onbekend. Blokkeer tot herstel.
            self::write($path, ['pending' => true]);
            try {
                $games = $this->request($state, $query, $deadline, $retryUnauthorized);
            } catch (ProviderException|RateLimitExceeded|RateLimitUnavailable $error) {
                self::write($path, $state);
                throw $error;
            }
            self::write($path, $state);
            return $games;
        } finally {
            fclose($lock);
        }
    }

    private function request(array &$state, string $query, int $deadline, bool $retryUnauthorized): array
    {
        for ($attempt = 0; ; $attempt++) {
            if ($deadline - hrtime(true) < 100_000_000) throw self::unavailable();
            $now = $this->now();
            if ($state['expires'] <= $now + 60_000) {
                $state['token'] = null;
                $state['expires'] = 0;
                try {
                    $auth = $this->http->twitchToken($this->clientId, $this->secret, $deadline);
                    $ttl = $auth['expires_in'] ?? null;
                    if (!self::validToken($auth['access_token'] ?? null) || !is_int($ttl) || $ttl <= 70 || $ttl > 31_536_000
                        || !is_string($auth['token_type'] ?? null) || strtolower($auth['token_type']) !== 'bearer') {
                        throw self::unavailable();
                    }
                    $state['token'] = $auth['access_token'];
                    $state['expires'] = $now + $ttl * 1000;
                } catch (ProviderException $error) {
                    throw $this->pause($state, max(30, $error->retryAfter));
                }
            }

            try {
                $games = $this->http->igdbGames($this->clientId, $state['token'], $query, $deadline);
                $state['finished'][] = $this->now();
                return $games;
            } catch (ProviderException $error) {
                // Tel ook mislukte verzoeken. De exclusieve lock beschermt de gebruikte tokengeneratie.
                $state['finished'][] = $this->now();
                if ($error->upstreamStatus === 400 && $error->retryAfter === 0) {
                    // Een geweigerde query zonder wachttijd geldt alleen voor deze aanvrager.
                    throw new ProviderException(502, 'provider_error', 'Media provider rejected this request.');
                }
                if ($error->upstreamStatus === 401) {
                    $state['token'] = null;
                    $state['expires'] = 0;
                    if ($retryUnauthorized && $attempt === 0 && !$error->retryAfter && count($state['finished']) < 4) continue;
                }
                $delay = in_array($error->upstreamStatus, [401, 403, 429], true) ? 30 : 5;
                throw $this->pause($state, max($delay, $error->retryAfter), $error->status);
            }
        }
    }

    private function pause(array &$state, int $seconds, int $status = 503): ProviderException
    {
        $now = $this->now();
        $state['until'] = $seconds > intdiv(PHP_INT_MAX - $now, 1000) ? PHP_INT_MAX : $now + $seconds * 1000;
        return $status === 502
            ? new ProviderException(502, 'provider_error', 'Media provider returned invalid data.', $seconds)
            : self::unavailable($seconds);
    }

    private function statePath(): string
    {
        if (!str_starts_with($this->directory, '/') && !preg_match('~^[A-Za-z]:[\\\\/]~D', $this->directory)) {
            throw self::unavailable();
        }
        $dir = realpath($this->directory);
        if (!$dir || !is_dir($dir) || !is_writable($dir)
            || (DIRECTORY_SEPARATOR === '/' && (@fileperms($dir) & 0777) !== 0700)
            || !preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $this->environment)
            || !preg_match('/^[a-zA-Z0-9]{1,128}$/D', $this->clientId)
            || $this->secret === '' || strlen($this->secret) > 512) throw self::unavailable();
        foreach ([dirname(__DIR__, 3), $_SERVER['DOCUMENT_ROOT'] ?? ''] as $candidate) {
            $root = $candidate === '' ? false : realpath($candidate);
            if ($root && str_starts_with(strtolower($dir . DIRECTORY_SEPARATOR),
                strtolower(rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR))) throw self::unavailable();
        }
        return $dir . DIRECTORY_SEPARATOR . 'igdb-' . hash('sha256', $this->environment . ':' . $this->clientId) . '.json';
    }

    private function read(string $path): array
    {
        $generation = hash_hmac('sha256', $this->clientId, $this->secret);
        $empty = ['generation' => $generation, 'token' => null, 'expires' => 0, 'until' => 0, 'finished' => []];
        clearstatcache(true, $path);
        if (is_link($path)) throw self::invalidState();
        if (!file_exists($path)) return $empty;
        if (!is_file($path) || (DIRECTORY_SEPARATOR === '/' && (@fileperms($path) & 0777) !== 0600)) throw self::invalidState();
        $raw = @file_get_contents($path, length: 4097);
        if (!is_string($raw) || strlen($raw) > 4096) throw self::invalidState();
        $state = json_decode($raw, true, 4);
        if ($state === ['pending' => true]) {
            error_log('IGDB coordination: pending_reservation');
            throw self::unavailable();
        }
        if (!is_array($state) || array_keys($state) !== array_keys($empty)
            || !is_string($state['generation']) || !is_int($state['expires']) || $state['expires'] < 0
            || !is_int($state['until']) || $state['until'] < 0 || !is_array($state['finished'])
            || !array_is_list($state['finished']) || count($state['finished']) > 4
            || ($state['token'] === null ? $state['expires'] !== 0 : !self::validToken($state['token']))) {
            throw self::invalidState();
        }
        $now = $this->now();
        foreach ($state['finished'] as $at) {
            if (!is_int($at) || $at < 0 || $at > $now) throw self::invalidState();
        }
        // Behoud de limieten bij rotatie van het geheim, maar gebruik het oude token niet opnieuw.
        if (!hash_equals($generation, $state['generation'])) {
            $state = array_replace($empty, ['until' => $state['until'], 'finished' => $state['finished']]);
        }
        return $state;
    }

    private static function write(string $path, #[\SensitiveParameter] array $state): void
    {
        $json = json_encode($state, JSON_THROW_ON_ERROR);
        $tmp = $path . '.tmp';
        if (is_link($tmp) || @file_put_contents($tmp, $json) !== strlen($json)
            || !@chmod($tmp, 0600) || !@rename($tmp, $path)) {
            error_log('IGDB coordination: state_write_failed');
            throw self::unavailable();
        }
    }

    private static function invalidState(): ProviderException
    {
        error_log('IGDB coordination: invalid_state');
        return self::unavailable();
    }

    private static function validToken(#[\SensitiveParameter] mixed $token): bool
    {
        return is_string($token) && preg_match('/^[a-zA-Z0-9._~+\/-]{1,1024}={0,2}$/D', $token) === 1;
    }

    private static function unavailable(int $retryAfter = 0): ProviderException
    {
        return new ProviderException(503, 'provider_unavailable', 'Media provider is unavailable.', $retryAfter);
    }

    private function now(): int
    {
        return $this->clockMs ? ($this->clockMs)() : (int) floor(microtime(true) * 1000);
    }
}
