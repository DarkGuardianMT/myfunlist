<?php

declare(strict_types=1);

namespace MyFunList\Infrastructure {
    function session_write_close(): bool
    {
        $closed = \session_write_close();
        if ($closed) header('X-Fixture-Session-Released: yes');
        return $closed;
    }
}

namespace MyFunList\RateLimit {
    function time(): int
    {
        return $GLOBALS['fixtureAdmissionTime'] ?? \time();
    }
}

namespace MyFunList\Provider {
    function curl_setopt_array(\CurlHandle $handle, array $options): bool
    {
        if (isset($options[CURLOPT_WRITEFUNCTION])) {
            $GLOBALS['fixtureBodyWriter'] = $options[CURLOPT_WRITEFUNCTION];
        }
        return \curl_setopt_array($handle, $options);
    }

    function curl_exec(\CurlHandle $handle): bool
    {
        $url = \curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
        if (!isset($GLOBALS['fixtureAdmissionTime']) || parse_url($url, PHP_URL_HOST) !== 'api.themoviedb.org'
            || session_status() === PHP_SESSION_ACTIVE) {
            throw new \RuntimeException('Fixture must not contact a provider or hold a session lock.');
        }
        header('X-Fixture-Provider-Started: yes');
        $path = (string) parse_url($url, PHP_URL_PATH);
        $body = str_contains($path, '/search/') ? '{"results":[]}'
            : json_encode(['id' => (int) basename($path), 'title' => 'Synthetic title'], JSON_THROW_ON_ERROR);
        ($GLOBALS['fixtureBodyWriter'])($handle, $body);
        return true;
    }

    function curl_getinfo(\CurlHandle $handle, int $option): mixed
    {
        return $option === CURLINFO_RESPONSE_CODE ? 200 : \curl_getinfo($handle, $option);
    }
}

namespace {
    use MyFunList\Config;

    require dirname(__DIR__, 2) . '/config/environment.php';
    require __DIR__ . '/database.php';
    assertSafeTestDatabase(Config::database(), $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV'));
    if (($_SERVER['HTTP_X_FIXTURE_COVER_UPLOADS'] ?? '') === 'off') {
        $_ENV['TIER_LIST_CUSTOM_COVERS_ENABLED'] = 'false';
        $_ENV['TIER_LIST_COVER_TOTAL_BYTES'] = '0';
        $_ENV['TIER_LIST_COVER_CUSTOM_BYTES'] = '0';
    }
    $client = $_SERVER['HTTP_X_FIXTURE_CLIENT'] ?? '';
    if (preg_match('/^[1-8][0-9]$/D', $client)) {
        $_SERVER['REMOTE_ADDR'] = '192.0.2.' . $client;
        $_ENV['TMDB_API_TOKEN'] = 'synthetic-only';
        $GLOBALS['fixtureAdmissionTime'] = (int) $client < 30 ? 2000000000 : 2000000060;
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    $libraryDelete = $method === 'DELETE' && preg_match('~^/api/v1/library/[0-9]+$~D', (string) $path) === 1;
    $libraryRead = $method === 'GET' && $path === '/api/v1/library';
    $libraryFixture = $_SERVER['HTTP_X_FIXTURE_LIBRARY_OUTCOME'] ?? '';
    if (($libraryDelete || $libraryRead) && $libraryFixture === 'database-unavailable') {
        $_ENV['DB_PORT'] = 'fixture-invalid';
    }

    $replaceResponse = $libraryDelete && $libraryFixture === 'replace-after-commit';
    if ($replaceResponse) ob_start();
    require dirname(__DIR__, 2) . '/public/index.php';
    if ($replaceResponse) {
        $body = ob_get_clean();
        if (http_response_code() !== 204 || $body !== '') {
            throw new \RuntimeException('Expected an empty 204 before replacing the fixture response.');
        }
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        echo '{"error":{"code":"fixture_gateway_unavailable","message":"Fixture response replaced."}}';
    }
}
