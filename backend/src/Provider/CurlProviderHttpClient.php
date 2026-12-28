<?php

declare(strict_types=1);

namespace MyFunList\Provider;

use CurlHandle;
use DateTimeImmutable;
use DateTimeZone;
use JsonException;

final class CurlProviderHttpClient implements ProviderHttpClient, IgdbTransport
{
    public function __construct(private readonly ?ProviderAdmission $admission = null)
    {
    }

    public function get(string $url, array $headers = []): array
    {
        return $this->request($url, $headers);
    }

    public function twitchToken(string $clientId, #[\SensitiveParameter] string $secret, int $deadlineNs): array
    {
        return $this->request('https://id.twitch.tv/oauth2/token', ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['client_id' => $clientId, 'client_secret' => $secret, 'grant_type' => 'client_credentials']),
            $deadlineNs);
    }

    public function igdbGames(string $clientId, #[\SensitiveParameter] string $token, string $query, int $deadlineNs): array
    {
        return $this->request('https://api.igdb.com/v4/games', [
            'Content-Type: text/plain', 'Client-ID: ' . $clientId, 'Authorization: Bearer ' . $token,
        ], $query, $deadlineNs, true);
    }

    private function request(
        string $url,
        #[\SensitiveParameter] array $headers,
        #[\SensitiveParameter] ?string $post = null,
        ?int $deadlineNs = null,
        bool $list = false,
    ): array
    {
        $handle = curl_init($url);
        if (!$handle instanceof CurlHandle) {
            throw new ProviderException(503, 'provider_unavailable', 'Media provider is unavailable.');
        }

        $body = '';
        $retryAfter = 0;
        $options = [
            CURLOPT_HTTPHEADER => ['Accept: application/json', ...$headers],
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'MyFunList/1.0',
            CURLOPT_HEADERFUNCTION => static function (CurlHandle $_handle, string $line) use (&$retryAfter): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $retryAfter = 0;
                } elseif (stripos($line, 'Retry-After:') === 0) {
                    $value = trim(substr($line, strlen('Retry-After:')));
                    $retryAfter = max($retryAfter, self::retryAfterSeconds($value, time()));
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function (CurlHandle $_handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 1048576) {
                    return 0;
                }
                $body .= $chunk;

                return strlen($chunk);
            },
        ];
        if ($post !== null) $options[CURLOPT_POSTFIELDS] = $post;
        $configured = curl_setopt_array($handle, $options);

        try {
            if (!$configured) throw new ProviderException(503, 'provider_unavailable', 'Media provider is unavailable.');
            $prepare = static function (int $remaining) use ($handle, $deadlineNs): void {
                if ($deadlineNs !== null) {
                    $remaining = min($remaining, intdiv($deadlineNs - hrtime(true), 1_000_000));
                    if ($remaining < 100) throw new ProviderException(503, 'provider_unavailable', 'Provider deadline exceeded.');
                }
                if (!curl_setopt_array($handle, [
                    CURLOPT_CONNECTTIMEOUT_MS => min(3000, $remaining),
                    CURLOPT_TIMEOUT_MS => $remaining,
                ])) throw new ProviderException(503, 'provider_unavailable', 'Media provider is unavailable.');
            };
            if ($this->admission !== null) {
                $this->admission->admit((string) parse_url($url, PHP_URL_HOST), $prepare);
            } elseif ($deadlineNs !== null) {
                $prepare(8000);
            }
            if (!curl_exec($handle)) {
                throw new ProviderException(503, 'provider_unavailable', 'Media provider is unavailable.', $retryAfter);
            }
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        } finally {
            curl_close($handle);
        }

        if ($status === 404 && $post === null) {
            throw new ProviderException(404, 'media_not_found', 'Media was not found.', $retryAfter);
        }
        if (in_array($status, [401, 403, 429], true) || $status >= 500) {
            throw new ProviderException(503, 'provider_unavailable', 'Media provider is unavailable.', $retryAfter, $status);
        }
        if ($status !== 200) {
            throw new ProviderException(502, 'provider_error', 'Media provider could not resolve this item.', $retryAfter, $status);
        }

        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ProviderException(502, 'provider_error', 'Media provider returned invalid data.', $retryAfter);
        }
        if (!is_array($decoded) || !str_starts_with(ltrim($body), $list ? '[' : '{')) {
            throw new ProviderException(502, 'provider_error', 'Media provider returned invalid data.', $retryAfter);
        }

        return $decoded;
    }

    private static function retryAfterSeconds(string $value, int $now): int
    {
        if (ctype_digit($value)) {
            $seconds = filter_var(ltrim($value, '0') ?: '0', FILTER_VALIDATE_INT);
            return $seconds === false ? PHP_INT_MAX : $seconds;
        }

        $time = '\d{2}:\d{2}:\d{2}';
        $legacy = false;
        if (preg_match("/^([A-Za-z]{3}), (\d{2}) ([A-Za-z]{3}) (\d{4}) ($time) GMT$/D", $value, $parts)) {
            [, $weekday, $day, $month, $year, $clock] = $parts;
        } elseif (preg_match("/^([A-Za-z]+), (\d{2})-([A-Za-z]{3})-(\d{2}) ($time) GMT$/D", $value, $parts)) {
            [, $weekday, $day, $month, $year, $clock] = $parts;
            $limit = (new DateTimeImmutable('@' . $now))->modify('+50 years');
            $year = intdiv((int) $limit->format('Y'), 100) * 100 + (int) $year;
            $legacy = true;
        } elseif (preg_match("/^([A-Za-z]{3}) ([A-Za-z]{3}) ( \d|\d{2}) ($time) (\d{4})$/D", $value, $parts)) {
            [, $weekday, $month, $day, $clock, $year] = $parts;
        } else {
            return 0;
        }

        $leapSecond = $clock === '23:59:60';
        if ($leapSecond) $clock = '23:59:59';
        $day = (int) $day;
        $utc = new DateTimeZone('UTC');
        $date = DateTimeImmutable::createFromFormat('!j M Y H:i:s', "$day $month $year $clock", $utc);
        if ($legacy && $date !== false && $date > $limit) {
            $year -= 100;
            $date = DateTimeImmutable::createFromFormat('!j M Y H:i:s', "$day $month $year $clock", $utc);
        }
        if ($date === false || DateTimeImmutable::getLastErrors() !== false
            || ($legacy ? $date->format('l') : $date->format('D')) !== $weekday) return 0;

        if ($leapSecond) $date = $date->modify('+1 second');
        if ($date <= new DateTimeImmutable('@' . $now)) return 0;
        $timestamp = filter_var($date->format('U'), FILTER_VALIDATE_INT);
        return $timestamp === false ? PHP_INT_MAX : $timestamp - $now;
    }
}
