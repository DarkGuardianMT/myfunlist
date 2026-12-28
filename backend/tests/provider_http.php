<?php

declare(strict_types=1);

namespace MyFunList\Provider {
    // Vervang alleen in dit testproces cURL-I/O; de echte status- en bodyverwerking blijft actief.
    final class ScriptedCurl
    {
        public static int $status = 200;
        public static string $body = '{"id":42}';
        public static bool $timeout = false;
        public static array $options = [];
        public static array $headers = [];
        public static int $now = 0;
        public static string $url = '';
    }

    function curl_init(string $url): \CurlHandle|false
    {
        ScriptedCurl::$url = $url;
        ScriptedCurl::$options = [];
        return \curl_init($url);
    }

    function curl_setopt_array(\CurlHandle $handle, array $options): bool
    {
        ScriptedCurl::$options = $options + ScriptedCurl::$options;
        return true;
    }

    function curl_exec(\CurlHandle $handle): bool
    {
        foreach (ScriptedCurl::$headers as $line) {
            ScriptedCurl::$options[CURLOPT_HEADERFUNCTION]($handle, $line);
        }
        if (ScriptedCurl::$timeout) {
            return false;
        }
        $writer = ScriptedCurl::$options[CURLOPT_WRITEFUNCTION];
        return $writer($handle, ScriptedCurl::$body) === strlen(ScriptedCurl::$body);
    }

    function curl_getinfo(\CurlHandle $handle, int $option): int
    {
        return ScriptedCurl::$status;
    }

    function curl_close(\CurlHandle $handle): void
    {
        \curl_close($handle);
    }

    function time(): int
    {
        return ScriptedCurl::$now;
    }
}

namespace {
    use MyFunList\Provider\CurlProviderHttpClient;
    use MyFunList\Provider\ProviderException;
    use MyFunList\Provider\ScriptedCurl;

    require dirname(__DIR__) . '/vendor/autoload.php';

    $checks = 0;
    function verifyProviderHttp(bool $condition, string $message): void
    {
        global $checks;
        $checks++;
        if (!$condition) throw new RuntimeException($message);
    }

    $client = new CurlProviderHttpClient();
    verifyProviderHttp($client->get('https://example.test/fixture?key=fixture-secret') === ['id' => 42],
        'Valid provider JSON should decode normally.');
    $options = ScriptedCurl::$options;
    verifyProviderHttp($options[CURLOPT_CONNECTTIMEOUT] === 3 && $options[CURLOPT_TIMEOUT] === 8
        && $options[CURLOPT_FOLLOWLOCATION] === false && $options[CURLOPT_SSL_VERIFYPEER] === true
        && $options[CURLOPT_SSL_VERIFYHOST] === 2, 'Provider timeout, redirect and TLS protections changed.');

    $cases = [
        [401, 'fixture-secret upstream auth failure', false, 503, 'provider_unavailable'],
        [403, 'fixture-secret upstream forbidden', false, 503, 'provider_unavailable'],
        [404, 'fixture-secret missing', false, 404, 'media_not_found'],
        [429, 'fixture-secret quota', false, 503, 'provider_unavailable'],
        [500, 'fixture-secret server failure', false, 503, 'provider_unavailable'],
        [502, 'fixture-secret upstream gateway', false, 503, 'provider_unavailable'],
        [503, 'fixture-secret unavailable', false, 503, 'provider_unavailable'],
        [400, 'fixture-secret invalid request', false, 502, 'provider_error'],
        [200, '{"id":42}', true, 503, 'provider_unavailable'],
        [200, 'fixture-secret not JSON', false, 502, 'provider_error'],
        [200, '[]', false, 502, 'provider_error'],
        [200, 'null', false, 502, 'provider_error'],
        [200, str_repeat('x', 1048577), false, 503, 'provider_unavailable'],
    ];
    foreach ($cases as [$status, $body, $timeout, $expectedStatus, $expectedCode]) {
        ScriptedCurl::$status = $status;
        ScriptedCurl::$body = $body;
        ScriptedCurl::$timeout = $timeout;
        try {
            $client->get('https://example.test/fixture?key=fixture-secret');
        } catch (ProviderException $exception) {
            verifyProviderHttp($exception->status === $expectedStatus && $exception->errorCode === $expectedCode,
                'Provider HTTP failures must distinguish unavailable services from malformed data.');
            verifyProviderHttp(!str_contains($exception->getMessage(), 'fixture-secret')
                && !str_contains($exception->getMessage(), 'https://'), 'Provider errors leaked upstream information.');
            continue;
        }
        throw new RuntimeException('Expected provider HTTP failure.');
    }

    ScriptedCurl::$status = 429;
    ScriptedCurl::$body = '{}';
    ScriptedCurl::$now = strtotime('2026-01-05T23:59:59Z');
    $later = ScriptedCurl::$now + 1800;
    $legacyFuture = new DateTimeImmutable('2075-01-06T00:29:59Z');
    $farFuture = new DateTimeImmutable('9999-12-31T23:59:59Z');
    $fromNow = static function (DateTimeImmutable $future): int {
        $timestamp = filter_var($future->format('U'), FILTER_VALIDATE_INT);
        return $timestamp === false ? PHP_INT_MAX : $timestamp - ScriptedCurl::$now;
    };
    foreach ([
        [['Retry-After: 0001800'], 1800],
        [['Retry-After: 172800', 'Retry-After: 60'], 172800],
        [['Retry-After: ' . str_repeat('9', 90)], PHP_INT_MAX],
        [['Retry-After: ' . PHP_INT_MAX], PHP_INT_MAX],
        [['retry-after: ' . gmdate('D, d M Y H:i:s', $later) . ' GMT'], 1800],
        [['Retry-After: ' . gmdate('l, d-M-y H:i:s', $later) . ' GMT'], 1800],
        [['Retry-After: ' . gmdate('D M  j H:i:s Y', $later)], 1800],
        [['Retry-After: ' . $legacyFuture->format('l, d-M-y H:i:s') . ' GMT'], $fromNow($legacyFuture)],
        [['Retry-After: ' . $farFuture->format('D, d M Y H:i:s') . ' GMT'], $fromNow($farFuture)],
        [['Retry-After: Mon, 05 Jan 2026 23:59:60 GMT'], 1],
        [['Retry-After: Thu, 05 Jan 2023 23:59:59 GMT'], 0],
        [['Retry-After: Tue, 31 Feb 2026 00:00:00 GMT', 'Retry-After: fixture-secret'], 0],
        [['Retry-After: -9999'], 0],
        [[], 0],
    ] as [$headers, $expected]) {
        ScriptedCurl::$headers = ["HTTP/1.1 200 Connection established\r\n", "Retry-After: 9999\r\n",
            "HTTP/2 429\r\n", ...array_map(static fn ($header) => $header . "\r\n", $headers)];
        try {
            $client->get('https://example.test/fixture');
            throw new RuntimeException('Expected provider throttling.');
        } catch (ProviderException $exception) {
            verifyProviderHttp($exception->retryAfter === $expected, 'Only a valid final upstream retry delay may be retained.');
        }
    }
    ScriptedCurl::$timeout = true;
    ScriptedCurl::$headers = ["HTTP/2 429\r\n", "Retry-After: 172800\r\n"];
    try {
        $client->get('https://example.test/fixture');
        throw new RuntimeException('Expected an incomplete provider response.');
    } catch (ProviderException $exception) {
        verifyProviderHttp($exception->retryAfter === 172800, 'Retain the upstream retry instruction after a body timeout.');
    }
    ScriptedCurl::$timeout = false;
    ScriptedCurl::$headers = [];
    ScriptedCurl::$status = 200;
    ScriptedCurl::$body = '{"token_type":"bearer"}';
    $deadline = hrtime(true) + 2_000_000_000;
    $client->twitchToken('fixture', 'fixture&secret', $deadline);
    $options = ScriptedCurl::$options;
    verifyProviderHttp(ScriptedCurl::$url === 'https://id.twitch.tv/oauth2/token'
        && $options[CURLOPT_POSTFIELDS] === 'client_id=fixture&client_secret=fixture%26secret&grant_type=client_credentials'
        && $options[CURLOPT_TIMEOUT_MS] <= 2000 && !$options[CURLOPT_FOLLOWLOCATION],
        'Twitch must use a bounded form POST without credentials in the URL.');
    ScriptedCurl::$body = '[{"id":42}]';
    verifyProviderHttp($client->igdbGames('fixture', 'opaque', 'fields id;', $deadline) === [['id' => 42]]
        && ScriptedCurl::$url === 'https://api.igdb.com/v4/games'
        && ScriptedCurl::$options[CURLOPT_POSTFIELDS] === 'fields id;'
        && in_array('Authorization: Bearer opaque', ScriptedCurl::$options[CURLOPT_HTTPHEADER], true)
        && in_array('Client-ID: fixture', ScriptedCurl::$options[CURLOPT_HTTPHEADER], true),
        'IGDB requires a list response and fixed authenticated endpoint.');
    foreach ([[200, 502], [400, 502], [401, 503], [404, 502]] as [$status, $expected]) {
        ScriptedCurl::$status = $status;
        ScriptedCurl::$body = '{"error":"private text"}';
        try {
            $client->igdbGames('fixture', 'opaque', 'fields id;', $deadline);
            throw new RuntimeException('Unexpected IGDB response accepted.');
        } catch (ProviderException $error) {
            verifyProviderHttp($error->status === $expected && $error->upstreamStatus === ($status === 200 ? null : $status)
                && !str_contains($error->getMessage(), 'private'), 'Wrong IGDB error mapping.');
        }
    }
    try {
        $client->twitchToken('fixture', 'fixture', hrtime(true) - 1);
        throw new RuntimeException('Expired deadline accepted.');
    } catch (ProviderException $error) {
        verifyProviderHttp($error->status === 503, 'Timeout setup must fail closed.');
    }
    echo 'Provider HTTP checks passed (', $checks, " assertions; no network requests).\n";
}
