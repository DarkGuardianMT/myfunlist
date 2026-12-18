<?php

declare(strict_types=1);

use MyFunList\Http\Controllers\NetherlandsCinemaController;
use MyFunList\Http\JsonResponse;
use MyFunList\Provider\ProviderException;
use MyFunList\Provider\ProviderHttpClient;
use MyFunList\Provider\ProviderMediaResolver;
use MyFunList\RateLimit\RateLimitExceeded;
use MyFunList\RateLimit\RateLimitUnavailable;

require dirname(__DIR__) . '/vendor/autoload.php';

function verifyCinema(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function cinemaData(NetherlandsCinemaController $controller): array
{
    $response = $controller();
    verifyCinema($response->status === 200, 'Expected a usable cinema collection.');
    return json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR)['data'];
}

function cinemaHeaders(JsonResponse $response): array
{
    return (new ReflectionProperty(JsonResponse::class, 'headers'))->getValue($response);
}

if (($argv[1] ?? null) === 'concurrent-reader') {
    $controller = new NetherlandsCinemaController($argv[2], static function (): never {
        throw new RuntimeException('An overlapping reader started a second provider call.');
    }, static fn (): int => (int) $argv[3]);
    $response = $controller();
    echo json_encode([$response->status, json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR), cinemaHeaders($response)], JSON_THROW_ON_ERROR);
    exit;
}

function cinemaReader(string $directory, int $now): array
{
    $process = proc_open([PHP_BINARY, __FILE__, 'concurrent-reader', $directory, (string) $now],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, options: ['bypass_shell' => true]);
    verifyCinema(is_resource($process), 'Could not create an overlapping reader.');
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    verifyCinema(proc_close($process) === 0 && $errors === '', 'Overlapping reader failed.');
    return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
}

$_ENV['TMDB_API_TOKEN'] = 'fixture-token';
$provider = new class implements ProviderHttpClient {
    public int $calls = 0;
    public string $mode = 'success';

    public function get(string $url, array $headers = []): array
    {
        $this->calls++;
        verifyCinema($url === 'https://api.themoviedb.org/3/movie/now_playing?region=NL&language=en-US&page=1', 'Expected the fixed NL request.');
        verifyCinema($headers === ['Authorization: Bearer fixture-token'], 'Expected the server credential.');
        return match ($this->mode) {
            'limited' => throw new ProviderException(429, 'provider_unavailable', 'fixture-token', 7200),
            'admission' => throw new RateLimitExceeded(40, true, 40),
            'day_limit' => throw new ProviderException(429, 'provider_unavailable', 'fixture-token', 172800),
            'extreme_limit' => throw new ProviderException(429, 'provider_unavailable', 'fixture-token', PHP_INT_MAX),
            'malformed' => ['results' => [['id' => 42, 'title' => '']]],
            'empty' => ['results' => [], 'total_results' => 0],
            default => ['dates' => ['minimum' => '2026-12-01', 'maximum' => '2026-12-31'], 'results' => [
                ['id' => 42, 'title' => 'Synthetic film', 'poster_path' => '/film.jpg', 'release_date' => '2026-12-07'],
                ['id' => '42', 'title' => 'Duplicate'], ['id' => 'bad', 'title' => 'Invalid'],
                ...array_map(static fn ($id) => ['id' => $id, 'title' => 'Film ' . $id], range(51, 62)),
            ]],
        };
    }
};

$directory = sys_get_temp_dir() . '/myfunlist-cinema-' . bin2hex(random_bytes(8));
verifyCinema(mkdir($directory, 0700), 'Could not create the isolated cache fixture directory.');
$started = $now = 1800000000;
$clock = static function () use (&$now): int { return $now; };
$resolver = new ProviderMediaResolver($provider);
$readDuringRefresh = null;
$fixturePath = $directory . '/tmdb-now-playing-nl-en-us-1-v1';
$logPath = $directory . '/cache.log';
$oldLog = ini_set('error_log', $logPath);
$blockCooldownWrite = false;
$loader = static function () use ($resolver, $directory, $fixturePath, &$now, &$readDuringRefresh, &$blockCooldownWrite): array {
    if ($readDuringRefresh !== null) {
        $readDuringRefresh = cinemaReader($directory, $now);
    }
    if ($blockCooldownWrite) verifyCinema(mkdir($fixturePath . '.tmp'), 'Could not block the cooldown write.');
    return $resolver->netherlandsNowPlaying();
};

try {
    $disabled = new NetherlandsCinemaController('', $loader, $clock);
    $missing = new NetherlandsCinemaController($directory . '/missing', $loader, $clock);
    $public = new NetherlandsCinemaController(dirname(__DIR__) . '/public', $loader, $clock);
    verifyCinema($disabled()->status === 404 && $missing()->status === 503 && $public()->status === 503
        && $provider->calls === 0, 'Disabled, unavailable and web-facing cache paths must prevent an outbound start.');

    $controller = new NetherlandsCinemaController($directory, $loader, $clock);

    $holder = fopen($fixturePath . '.lock', 'c');
    verifyCinema($holder !== false && flock($holder, LOCK_EX | LOCK_NB), 'Could not hold the fixture lock.');
    try {
        [$status, , $headers] = cinemaReader($directory, $now);
        verifyCinema($status === 503 && $headers['Retry-After'] === '5', 'A cold worker that loses the lock must ask for a brief retry.');
    } finally {
        fclose($holder);
    }

    unlink($fixturePath . '.lock');
    mkdir($fixturePath . '.lock');
    verifyCinema($controller()->status === 503 && $provider->calls === 0, 'An unusable lock path must prevent provider starts.');
    rmdir($fixturePath . '.lock');
    mkdir($fixturePath . '.tmp');
    verifyCinema($controller()->status === 503 && $provider->calls === 0, 'An unwritable cache must prevent provider starts.');
    rmdir($fixturePath . '.tmp');
    file_put_contents($fixturePath, '{invalid fixture-token');
    verifyCinema($controller()->status === 503 && $provider->calls === 0 && file_get_contents($fixturePath) === '{invalid fixture-token',
        'An invalid cache must fail closed without replacing evidence or attempting a refresh.');
    unlink($fixturePath);

    $denied = new NetherlandsCinemaController($directory, static fn () => throw new RateLimitExceeded(37), $clock);
    $rejection = $denied();
    verifyCinema($rejection->status === 503 && cinemaHeaders($rejection)['Retry-After'] === '37' && $provider->calls === 0,
        'A cold requester-specific denial must retain only that requester’s retry delay.');

    $readDuringRefresh = [];
    $first = cinemaData($controller);
    verifyCinema($readDuringRefresh[0] === 503 && $provider->calls === 1, 'Only the first cold worker may call TMDB.');
    verifyCinema($first['source'] === 'tmdb' && $first['region'] === 'NL' && !$first['stale']
        && $first['checkedAt'] === gmdate(DATE_ATOM, $now)
        && $first['releaseWindow'] === ['from' => '2026-12-01', 'to' => '2026-12-31'], 'Expected the collection provenance.');
    verifyCinema(array_column($first['items'], 'rank') === [1, 4, 5, 6, 7, 8, 9, 10]
        && $first['items'][0]['sourceId'] === '42' && $first['items'][0]['releaseYear'] === '2026', 'Expected source ranks and shared movie normalization.');
    verifyCinema(!str_contains(json_encode($first), 'fixture-token'), 'Credentials must stay outside the collection.');

    $now = $started + 86399;
    verifyCinema(cinemaReader($directory, $now)[1]['data'] === $first && $provider->calls === 1,
        'Another worker must reuse the snapshot through the freshness interval.');

    $now++;
    verifyCinema(cinemaData($denied)['stale'] && $provider->calls === 1,
        'A denied requester must still receive the stale snapshot and leave refresh available for others.');
    $provider->mode = 'limited';
    $stale = cinemaData($controller);
    verifyCinema($readDuringRefresh[0] === 200 && $readDuringRefresh[1]['data'] === $stale
        && $stale['stale'] && $stale['items'] === $first['items'] && $provider->calls === 2, 'Readers need stale data during one refresh.');
    $now += 7199;
    verifyCinema(cinemaData($controller) === $stale && $provider->calls === 2, 'Honor the longer upstream retry delay.');

    $now++;
    $provider->mode = 'malformed';
    verifyCinema(cinemaData($controller) === $stale && $provider->calls === 3, 'Malformed data must preserve the previous snapshot.');
    $now += 899;
    verifyCinema(cinemaData($controller) === $stale && $provider->calls === 3, 'Wait at least 15 minutes after a failure.');

    $now = $started + 172799;
    $provider->mode = 'admission';
    verifyCinema(cinemaData($controller) === $stale && $provider->calls === 4, 'Retain the snapshot on local admission denial.');
    $now++;
    verifyCinema($controller()->status === 503 && $provider->calls === 4, 'Expire the fallback at 48 hours even during cooldown.');

    $now += 900;
    $provider->mode = 'empty';
    $empty = cinemaData($controller);
    verifyCinema($empty['items'] === [] && !$empty['stale'] && $provider->calls === 5, 'Recover and cache a confirmed empty list.');
    verifyCinema(cinemaData($controller) === $empty && $provider->calls === 5, 'An empty result must also reduce provider traffic.');

    $readDuringRefresh = null;
    unlink($fixturePath);
    $provider->mode = 'day_limit';
    $rejection = $controller();
    verifyCinema($rejection->status === 503 && cinemaHeaders($rejection)['Retry-After'] === '172800',
        'A representable upstream delay longer than 24 hours must be forwarded in full.');
    $now += 172799;
    verifyCinema(cinemaHeaders($controller())['Retry-After'] === '1' && $provider->calls === 6,
        'Do not retry after an arbitrary shorter ceiling.');
    $now++;
    $provider->mode = 'extreme_limit';
    $rejection = $controller();
    verifyCinema($rejection->status === 503 && !isset(cinemaHeaders($rejection)['Retry-After']) && $provider->calls === 7,
        'A retry deadline that cannot fit must pause without advertising an earlier retry.');
    $now += 172800;
    verifyCinema($controller()->status === 503 && $provider->calls === 7, 'An out-of-range pause must survive subsequent requests.');

    unlink($fixturePath);
    $provider->mode = 'day_limit';
    $blockCooldownWrite = true;
    $rejection = $controller();
    verifyCinema($rejection->status === 503 && !isset(cinemaHeaders($rejection)['Retry-After']) && $provider->calls === 8,
        'An unwritable provider cooldown must retain the persisted pause.');
    rmdir($fixturePath . '.tmp');
    $blockCooldownWrite = false;
    $now += 901;
    verifyCinema($controller()->status === 503 && $provider->calls === 8, 'Recovery from a write failure must never allow an early provider retry.');

    unlink($fixturePath);
    $failure = new NetherlandsCinemaController($directory, static fn () => throw new RuntimeException('fixture-token'), $clock);
    try {
        $failure();
        throw new LogicException('Expected an unexpected loader failure to propagate.');
    } catch (RuntimeException $error) {
        verifyCinema($error->getMessage() === 'fixture-token' && cinemaHeaders($controller())['Retry-After'] === '900',
            'An unexpected loader error must log and replace the provisional pause with a finite retry.');
    }
    $now += 900;
    $provider->mode = 'success';
    verifyCinema($controller()->status === 200 && $provider->calls === 9, 'An unexpected loader error must allow later automatic recovery.');

    unlink($fixturePath);
    $noAdmission = new NetherlandsCinemaController($directory, $loader, $clock,
        static fn () => throw new RateLimitUnavailable('fixture-token'));
    verifyCinema(cinemaHeaders($noAdmission())['Retry-After'] === '900' && $provider->calls === 9,
        'Unavailable refresh rate-limit storage must cool down and stop before provider access.');
    $now += 900;
    $blockCooldownWrite = true;
    verifyCinema($controller()->status === 503 && $provider->calls === 10, 'A snapshot publication failure must preserve the safe pause.');
    rmdir($fixturePath . '.tmp');
    $blockCooldownWrite = false;
    verifyCinema($controller()->status === 503 && $provider->calls === 10, 'A paused cache must never refresh on every page visit.');

    $logs = file_get_contents($logPath);
    foreach (['invalid_directory', 'lock_open_failed', 'reservation_write_failed', 'cache_invalid',
        'retry_after_out_of_range', 'cooldown_write_failed', 'unexpected_refresh_failure', 'admission_unavailable',
        'snapshot_write_failed'] as $label) {
        verifyCinema(str_contains($logs, 'Netherlands cinema cache: ' . $label), 'Expected a sanitized diagnostic label.');
    }
    verifyCinema(!str_contains($logs, 'fixture-token') && !str_contains($logs, basename($directory))
        && !str_contains($logs, '/movie/now_playing'), 'Diagnostics must exclude credentials, private paths and provider URLs.');
    echo "Netherlands cinema normalization, shared cache and refresh failure checks passed.\n";
} finally {
    ini_set('error_log', (string) $oldLog);
    foreach (glob($directory . '/*') as $file) is_dir($file) ? rmdir($file) : unlink($file);
    rmdir($directory);
}
