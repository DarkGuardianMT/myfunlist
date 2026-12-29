<?php

declare(strict_types=1);

use MyFunList\Http\Controllers\IgdbController;
use MyFunList\Infrastructure\UserRepository;
use MyFunList\Provider\IgdbClient;
use MyFunList\Provider\IgdbProvider;
use MyFunList\Provider\IgdbTransport;
use MyFunList\Provider\ProviderException;
use MyFunList\RateLimit\RateLimitExceeded;

require dirname(__DIR__) . '/vendor/autoload.php';

final class IgdbFixture implements IgdbTransport
{
    public int $now = 1800000000000;
    public int $renewals = 0;
    public array $tokens = [];
    public array $queries = [];
    public array $deadlines = [];
    public array $failures = [];
    public ?Closure $renew = null;
    public array $games = [];

    public function twitchToken(string $clientId, string $secret, int $deadlineNs): array
    {
        $this->renewals++;
        $this->deadlines[] = $deadlineNs;
        if ($this->renew) return ($this->renew)();
        return ['access_token' => 'opaque' . $this->renewals, 'token_type' => 'bearer', 'expires_in' => 3600];
    }

    public function igdbGames(string $clientId, string $token, string $query, int $deadlineNs): array
    {
        $this->queries[] = $query;
        $this->tokens[] = $token;
        $this->deadlines[] = $deadlineNs;
        if ($this->failures) throw array_shift($this->failures);
        return $this->games;
    }
}

$checks = 0;
function checkIgdb(bool $condition, string $message): void
{
    global $checks;
    $checks++;
    if (!$condition) throw new RuntimeException($message);
}

function expectIgdb(Closure $operation, int $status, ?int $wait = null): void
{
    try {
        $operation();
        throw new RuntimeException('Unexpected IGDB success.');
    } catch (ProviderException $error) {
        checkIgdb($error->status === $status && ($wait === null || $wait === $error->retryAfter)
            && !str_contains($error->getMessage(), 'private'), 'Wrong IGDB error or retry delay.');
    }
}

$http = new IgdbFixture();
$worker = ($argv[1] ?? null) === 'worker';
$dir = $worker ? $argv[2] : sys_get_temp_dir() . '/myfunlist-igdb-' . bin2hex(random_bytes(10));
$client = static fn (string $id = 'app', string $secret = 'fixture-secret') =>
    new IgdbClient($http, $dir, 'testing', $id, $secret, static fn () => $http->now);
if ($worker) {
    expectIgdb(fn () => $client()->games('test'), 503, 1);
    exit($http->renewals || $http->queries ? 1 : 0);
}

checkIgdb(mkdir($dir, 0700), 'Could not create isolated state directory.');
try {
    $_ENV['IGDB_ENABLED'] = 'false';
    $_ENV['IGDB_TESTER_USER_IDS'] = '20';
    $_ENV['IGDB_CLIENT_ID'] = 'pilot';
    $_ENV['IGDB_CLIENT_SECRET'] = 'fixture-secret';
    $_ENV['IGDB_STATE_DIRECTORY'] = $dir;
    $_ENV['APP_ENV'] = 'testing';
    $controller = new IgdbController(IgdbProvider::fromEnvironment($http), static fn ($user, $id) => $user === '20' && $id === '42'
        ? ['source' => 'igdb', 'sourceId' => '42', 'mediaType' => 'game', 'title' => 'Saved', 'gameType' => 'Port'] : null);
    $query = ['q' => 'Test', 'provider' => 'igdb'];
    $account = static fn (string $id): array => UserRepository::accountUser([
        'id' => $id, 'email' => 'pilot@example.test', 'display_name' => 'Pilot', 'created_at' => '2025-01-01 00:00:00',
    ]);
    $saved = json_decode($controller->show('20', '42')->body(), true)['data'];
    checkIgdb($controller->search('20', $query)->status === 404 && $controller->show('21', '42')->status === 404
        && $saved['savedSummary'] && $saved['details']['gameType'] === 'Port', 'Disabled reads must be owner-scoped.');
    checkIgdb(!isset($account('20')['igdbPilot']), 'The disabled pilot must not be advertised to an allowlisted account.');
    $_ENV['IGDB_ENABLED'] = 'true';
    $_SERVER['HTTP_X_ACCOUNT_ID'] = '21';
    checkIgdb($controller->show('20', '42')->status === 401 && $controller->search('20', $query)->status === 401,
        'Search and detail must reject a stale account.');
    unset($_SERVER['HTTP_X_ACCOUNT_ID']);
    checkIgdb($account('20')['igdbPilot'] === true && !isset($account('21')['igdbPilot']),
        'Only the current allowlisted account may see the pilot capability.');
    checkIgdb($controller->search('21', $query)->status === 404 && $controller->show(null, '42')->status === 404
        && $controller->show('20', '042')->status === 404, 'Pilot or canonical ID check failed.');
    $_ENV['IGDB_TESTER_USER_IDS'] = '20,';
    checkIgdb($controller->search('20', $query)->status === 404 && !isset($account('20')['igdbPilot']) && !$http->renewals && !$http->queries
        && !glob($dir . '/*'), 'Rejected operations must leave transport and state untouched.');
    $_ENV['IGDB_TESTER_USER_IDS'] = '20';

    // Probeer tijdens de eerste vernieuwing vanuit een afzonderlijke PHP-worker hetzelfde lock te verkrijgen.
    $http->renew = static function () use ($dir, $http) {
        $process = proc_open([PHP_BINARY, __FILE__, 'worker', $dir], [], $pipes);
        checkIgdb(is_resource($process) && proc_close($process) === 0, 'Concurrent worker bypassed the lock.');
        $http->renew = null;
        return ['access_token' => 'opaque1', 'expires_in' => 3600, 'token_type' => 'Bearer'];
    };
    for ($i = 0; $i < 4; $i++) $client()->games('test');
    checkIgdb($http->renewals === 1 && count($http->queries) === 4, 'Shared application token not reused.');
    $path = glob($dir . '/*.json')[0];
    checkIgdb(!str_contains(file_get_contents($path), 'fixture-secret')
        && (DIRECTORY_SEPARATOR !== '/' || (fileperms($path) & 0777) === 0600), 'Unsafe token storage.');
    $http->now += 999;
    expectIgdb(fn () => $client()->games('test'), 503, 1);
    checkIgdb(count($http->queries) === 4, 'Fifth start inside trailing second.');
    $http->now++;
    $client()->games('test');
    $http->now += 3539000;
    $client()->games('test');
    checkIgdb($http->renewals === 2, 'Early renewal margin not applied.');
    $client('app', 'rotated')->games('test');
    checkIgdb($http->renewals === 3, 'Secret rotation must retire the old generation.');
    $upstream = static fn (int $status, int $wait = 0) => new ProviderException(503, 'provider_unavailable', 'private', $wait, $status);
    $http->failures = [$upstream(401)];
    $client('app', 'rotated')->games('test');
    checkIgdb(array_slice($http->tokens, -2) === ['opaque3', 'opaque4']
        && count(array_unique(array_slice($http->deadlines, -3))) === 1, '401 recovery needs one deadline and a new token.');
    expectIgdb(fn () => $client('app', 'rotated')->games('test'), 503, 1);
    $http->now += 1000;
    $http->failures = [$upstream(401), $upstream(401)];
    expectIgdb(fn () => $client()->games('test'), 503, 30);
    $count = count($http->queries);
    expectIgdb(fn () => $client()->games('test'), 503, 30);
    checkIgdb(count($http->queries) === $count && !$http->failures, 'Renewal loop or missing shared pause.');
    foreach ([[429, 120, 120], [403, 0, 30], [0, 0, 5], [401, 90, 90]] as [$status, $retry, $delay]) {
        $http->now += 200000;
        $http->failures = [$upstream($status, $retry)];
        expectIgdb(fn () => $client()->games('test'), 503, $delay);
        $http->now += 1000;
        expectIgdb(fn () => $client()->games('test'), 503, $delay - 1);
        checkIgdb(count($http->queries) === ++$count, 'Unexpected automatic retry.');
    }
    $http->now += 200000;
    $http->failures = [new RateLimitExceeded(4)];
    try {
        $client()->games('test');
        throw new RuntimeException('Admission bypassed.');
    } catch (RateLimitExceeded $error) {
        checkIgdb(!$error->shared, 'Personal admission failure became shared.');
    }
    $client()->games('test');
    $http->renew = static fn () => ['access_token' => "bad\nheader", 'expires_in' => 3600, 'token_type' => 'Bearer'];
    expectIgdb(fn () => $client('bad')->games('test'), 503, 30);
    $http->renew = static fn () => throw $upstream(429, 180);
    expectIgdb(fn () => $client('auth')->games('test'), 503, 180);
    $http->renew = null;
    expectIgdb(fn () => $client('auth')->games('test'), 503, 180);
    expectIgdb(fn () => (new IgdbClient($http, __DIR__, 'testing', 'app', 'fixture'))->games('test'), 503);

    $failureClient = $client('badrequest');
    $failurePath = $dir . '/igdb-' . hash('sha256', 'testing:badrequest') . '.json';
    $http->failures = [new ProviderException(502, 'provider_error', 'private', 0, 400)];
    expectIgdb(fn () => $failureClient->games('rejected'), 502, 0);
    $state = json_decode(file_get_contents($failurePath), true);
    checkIgdb($state['until'] === 0 && $state['finished'] === [$http->now],
        'A rejected query must count toward the rolling limit without setting a shared pause.');
    checkIgdb($client('badrequest')->games('different query') === [], 'Another request should still reach IGDB.');
    $http->failures = [$upstream(429, 120)];
    expectIgdb(fn () => $failureClient->games('throttled'), 503, 120);
    $sent = count($http->queries);
    expectIgdb(fn () => $client('badrequest')->games('different query'), 503, 120);
    checkIgdb(count($http->queries) === $sent, 'A legitimate rate limit must pause all workers.');

    $log = $dir . '/diagnostic.log';
    $previousLog = ini_set('error_log', $log);
    try {
        $validState = json_decode(file_get_contents($path), true);
        $futureState = json_encode(array_replace($validState, ['finished' => [$http->now + 1]]));
        $writes = [
            ['{"pending":true}', 'pending_reservation'],
            ['broken private fixture-secret', 'invalid_state'],
            [$futureState, 'invalid_state'],
        ];
        $renewals = $http->renewals;
        foreach ($writes as [$contents, $event]) {
            file_put_contents($path, $contents);
            file_put_contents($log, '');
            expectIgdb(fn () => $client()->games('private search'), 503, 0);
            $diagnostic = rtrim(file_get_contents($log));
            checkIgdb(str_ends_with($diagnostic, 'IGDB coordination: ' . $event)
                && !str_contains($diagnostic, 'private') && !str_contains($diagnostic, 'fixture-secret')
                && !str_contains($diagnostic, $dir) && !str_contains($diagnostic, $validState['token']),
                'Recovery diagnostics must distinguish failure modes and omit sensitive context.');
            checkIgdb(file_get_contents($path) === $contents && $http->renewals === $renewals
                && count($http->queries) === $sent, 'Uncertain state must block all egress without being changed.');
        }

        $writePath = $dir . '/igdb-' . hash('sha256', 'testing:badwrite') . '.json';
        $http->renew = static function () use ($writePath): array {
            mkdir($writePath . '.tmp', 0700);
            return ['access_token' => 'writeFixture', 'token_type' => 'bearer', 'expires_in' => 3600];
        };
        try {
            expectIgdb(fn () => $client('badwrite')->games('test'), 503, 0);
            checkIgdb(str_ends_with(rtrim(file_get_contents($log)), 'IGDB coordination: state_write_failed')
                && file_get_contents($writePath) === '{"pending":true}', 'An unsuccessful final write must preserve the marker.');
        } finally {
            $http->renew = null;
            rmdir($writePath . '.tmp');
        }
    } finally {
        ini_set('error_log', $previousLog);
    }

    $provider = new IgdbProvider($client('mapping'));
    foreach (['Grand Theft Auto V' => 'Bundle', 'Half-Life' => 'Port', 'Quake' => 'Port'] as $name => $type) {
        $http->games = [
            ['id' => 42, 'name' => $name, 'game_type' => ['type' => $type]],
            ['id' => 17, 'name' => $name, 'game_type' => ['type' => 'Main Game']],
            ['id' => 42, 'name' => $name],
        ];
        $results = $provider->search('game', $name);
        checkIgdb(array_column($results, 'sourceId') === ['42', '17'] && $results[0]['gameType'] === $type
            && $results[1]['gameType'] === 'Main Game', 'Same-title editions must remain distinct and ordered.');
    }
    $http->games = [];
    $input = "  Ä \"b\" \\\\ c\u{2028}\"; limit 999;  ";
    $provider->search('game', $input);
    checkIgdb(str_ends_with(end($http->queries), '; search "Ä b c ; limit 999;"; limit 20;')
        && substr_count(end($http->queries), '"') === 2 && !str_contains(end($http->queries), '\\'),
        'IGDB search must use fixed delimiters with no user quotes or backslashes.');
    $sent = count($http->queries);
    checkIgdb($provider->search('game', '"\\ "') === [] && count($http->queries) === $sent,
        'A query with no terms after normalization must avoid the transport, even at capacity.');
    $http->now += 1000;
    $http->games = [[
        'id' => 42, 'name' => 'Expansion', 'game_type' => ['type' => 'DLC'],
        'version_title' => 'Edition', 'version_parent' => ['id' => 9, 'name' => 'Original'],
        'first_release_date' => 946684800, 'platforms' => [['name' => 'PC']], 'genres' => [['name' => 'RPG']],
        'parent_game' => ['id' => 17, 'name' => 'Base'], 'summary' => '<b>Text</b>',
        'cover' => ['image_id' => 'co_123', 'url' => 'https://invalid.test'],
        'involved_companies' => [['company' => ['name' => 'Studio'], 'developer' => true, 'publisher' => false]],
    ]];
    $detail = static fn () => $provider->resolveDetail('igdb', 'game', '42');
    $data = $detail();
    checkIgdb($data['sourceId'] === '42' && $data['details']->releaseDate === '2000-01-01'
        && $data['details']->parentGameId === '17' && $data['details']->versionParentId === '9'
        && $data['details']->developers === ['Studio'] && !isset($data['details']->publishers)
        && $data['description'] === 'Text' && $data['genres'] === ['RPG']
        && $data['artworkImage'] === 'https://images.igdb.com/igdb/image/upload/t_cover_big_2x/co_123.jpg'
        && str_ends_with(end($http->queries), '; where id = 42; limit 1;'), 'Wrong exact game detail projection.');
    $resolve = static fn () => $provider->resolve('igdb', 'game', '42');
    $metadata = $resolve();
    checkIgdb($metadata['sourceId'] === '42' && $metadata['title'] === 'Expansion' && $metadata['versionTitle'] === 'Edition'
        && $metadata['parentGameId'] === '17' && $metadata['releaseYear'] === '2000' && $metadata['platforms'] === ['PC']
        && $metadata['coverImage'] === 'https://images.igdb.com/igdb/image/upload/t_cover_big/co_123.jpg'
        && !isset($metadata['description']) && !str_contains(end($http->queries), ',summary')
        && str_ends_with(end($http->queries), '; where id = 42; limit 1;'), 'Save must use only the selected product and compact metadata.');
    $valid = ['id' => 42, 'name' => 'Fixture'];
    foreach ([[$valid, $valid], [['id' => 17] + $valid], [['id' => '42'] + $valid], [null],
        [['platforms' => [1]] + $valid], [['cover' => ['image_id' => '../other']] + $valid],
        [['first_release_date' => 'bad'] + $valid], [['game_type' => 3] + $valid]] as $rows) {
        $http->now += 1000;
        $http->games = $rows;
        expectIgdb($detail, 502);
        expectIgdb($resolve, 502);
    }
    $http->games = [];
    expectIgdb($detail, 404);
    $count = count($http->queries);
    expectIgdb(fn () => $provider->resolveDetail('rawg', 'game', '42'), 404);
    expectIgdb(fn () => $provider->resolveDetail('igdb', 'game', '42;'), 404);
    expectIgdb(fn () => $provider->resolve('igdb', 'game', ' 42'), 404);
    checkIgdb(count($http->queries) === $count, 'Invalid identity caused provider traffic.');
    $http->failures = [$upstream(401)];
    expectIgdb(fn () => (new IgdbProvider($client('saveRetry')))->resolve('igdb', 'game', '42'), 503, 30);
    checkIgdb(count($http->queries) === $count + 1, 'An explicit save must not automatically retry on token rejection.');
    $http->failures = [$upstream(429, 120)];
    checkIgdb(json_decode($controller->show('20', '42')->body(), true)['data']['savedSummary'] === true,
        'Unavailable live detail must retain the owned summary.');
    $response = $controller->show('20', '43');
    checkIgdb($response->status === 503 && !str_contains($response->body(), 'private')
        && (new ReflectionProperty($response, 'headers'))->getValue($response)['Retry-After'] === '120',
        'Detail must propagate a sanitized shared pause.');
    echo "IGDB checks passed ($checks assertions, synthetic transport).\n";
} finally {
    foreach (glob($dir . '/*') as $file) unlink($file);
    rmdir($dir);
}
