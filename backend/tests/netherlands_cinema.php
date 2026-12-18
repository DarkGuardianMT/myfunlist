<?php

declare(strict_types=1);

use MyFunList\Http\Controllers\NetherlandsCinemaController;
use MyFunList\Provider\ProviderException;
use MyFunList\Provider\ProviderHttpClient;
use MyFunList\Provider\ProviderMediaResolver;
use MyFunList\RateLimit\RateLimitExceeded;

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

if (($argv[1] ?? null) === 'concurrent-reader') {
    $controller = new NetherlandsCinemaController($argv[2], static function (): never {
        throw new RuntimeException('An overlapping reader started a second provider call.');
    }, static fn (): int => (int) $argv[3]);
    $response = $controller();
    echo $response->status . ' ' . $response->body();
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
    [$status, $json] = explode(' ', $output, 2);
    return [(int) $status, json_decode($json, true, flags: JSON_THROW_ON_ERROR)];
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
            'admission' => throw new RateLimitExceeded(40, true),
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
$loader = static function () use ($resolver, $directory, &$now, &$readDuringRefresh): array {
    if ($readDuringRefresh !== null) {
        $readDuringRefresh = cinemaReader($directory, $now);
    }
    return $resolver->netherlandsNowPlaying();
};

try {
    $disabled = new NetherlandsCinemaController('', $loader, $clock);
    $missing = new NetherlandsCinemaController($directory . '/missing', $loader, $clock);
    $public = new NetherlandsCinemaController(dirname(__DIR__) . '/public', $loader, $clock);
    verifyCinema($disabled()->status === 404 && $missing()->status === 503 && $public()->status === 503
        && $provider->calls === 0, 'Disabled, unavailable and web-facing cache paths must prevent an outbound start.');

    $controller = new NetherlandsCinemaController($directory, $loader, $clock);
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
    echo "Netherlands cinema normalization, shared cache and refresh failure checks passed.\n";
} finally {
    foreach (glob($directory . '/*') as $file) unlink($file);
    rmdir($directory);
}
