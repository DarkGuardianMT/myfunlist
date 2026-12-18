<?php

declare(strict_types=1);

namespace MyFunList\Provider;

use CurlHandle;
use JsonException;

final class CurlProviderHttpClient implements ProviderHttpClient
{
    public function __construct(private readonly ?ProviderAdmission $admission = null)
    {
    }

    public function get(string $url, array $headers = []): array
    {
        $handle = curl_init($url);
        if (!$handle instanceof CurlHandle) {
            throw new ProviderException(503, 'provider_unavailable', 'Media provider is unavailable.');
        }

        $body = '';
        $retryAfter = 0;
        $configured = curl_setopt_array($handle, [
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
                    if (ctype_digit($value)) {
                        $retryAfter = (int) $value;
                    } elseif (preg_match('/^[A-Za-z]{3}, \d{2} [A-Za-z]{3} \d{4} \d{2}:\d{2}:\d{2} GMT$/D', $value) === 1) {
                        $retryAfter = max(0, (int) strtotime($value) - time());
                    }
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
        ]);

        try {
            if (!$configured) throw new ProviderException(503, 'provider_unavailable', 'Media provider is unavailable.');
            $this->admission?->admit((string) parse_url($url, PHP_URL_HOST), static function (int $remaining) use ($handle): void {
                if (!curl_setopt_array($handle, [
                    CURLOPT_CONNECTTIMEOUT_MS => min(3000, $remaining),
                    CURLOPT_TIMEOUT_MS => $remaining,
                ])) throw new ProviderException(503, 'provider_unavailable', 'Media provider is unavailable.');
            });
            if (!curl_exec($handle)) {
                throw new ProviderException(503, 'provider_unavailable', 'Media provider is unavailable.');
            }
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        } finally {
            curl_close($handle);
        }

        if ($status === 404) {
            throw new ProviderException(404, 'media_not_found', 'Media was not found.');
        }
        if (in_array($status, [401, 403, 429], true) || $status >= 500) {
            throw new ProviderException(503, 'provider_unavailable', 'Media provider is unavailable.', $retryAfter);
        }
        if ($status !== 200) {
            throw new ProviderException(502, 'provider_error', 'Media provider could not resolve this item.');
        }

        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ProviderException(502, 'provider_error', 'Media provider returned invalid data.');
        }
        if (!is_array($decoded) || !str_starts_with(ltrim($body), '{')) {
            throw new ProviderException(502, 'provider_error', 'Media provider returned invalid data.');
        }

        return $decoded;
    }
}
