<?php

declare(strict_types=1);

use MyFunList\Auth\AuthenticatedUser;
use MyFunList\Config;
use MyFunList\Http\ApiException;
use MyFunList\Infrastructure\Database;
use MyFunList\Library\LibraryImportService;
use MyFunList\Library\LibraryService;
use MyFunList\Lists\ListService;
use MyFunList\Provider\MediaResolver;
use MyFunList\Provider\ProviderAdmission;
use MyFunList\RateLimit\RateLimitExceeded;
use MyFunList\RateLimit\RateLimiter;
use MyFunList\TierLists\TierListService;

require dirname(__DIR__) . '/config/environment.php';
require __DIR__ . '/support/database.php';
require __DIR__ . '/support/tier_list_covers.php';

assertSafeTestDatabase(Config::database(), $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV'));
$database = new Database();
$policies = require dirname(__DIR__) . '/config/rate_limits.php';
$now = 2000000009;
$limiter = new RateLimiter($database, $policies, str_repeat('synthetic-', 4), clock: static function () use (&$now): int { return $now; });

function requireProtection(bool $condition, string $failure): void
{
    if (!$condition) throw new RuntimeException($failure);
}

function parallelProtection(string $mode, string $owner, array $values = []): array
{
    global $now;
    $workers = [];
    $start = (string) (microtime(true) + 1);
    try {
        $names = $mode === 'egress' ? range(11, 18) : ['left', 'right'];
        foreach ($names as $index => $name) {
            $process = proc_open([PHP_BINARY, __FILE__, $mode, $owner, (string) $name, $start, (string) $now, ...($values[$index] ?? [])],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            requireProtection(is_resource($process), 'Could not start guard-tested worker.');
            fclose($pipes[0]);
            $workers[] = [$process, $pipes];
        }
        $outcomes = [];
        foreach ($workers as [$process, $pipes]) {
            $result = stream_get_contents($pipes[1]);
            $failure = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            requireProtection(proc_close($process) === 0, 'Worker failed: ' . $failure);
            $outcomes[] = trim($result);
        }
        return $outcomes;
    } finally {
        foreach ($workers as [$process, $pipes]) {
            if (!is_resource($process)) continue;
            proc_terminate($process);
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) fclose($pipe);
            }
            proc_close($process);
        }
    }
}

if (isset($argv[1])) {
    [, $mode, $owner, $name, $start, $workerNow] = $argv;
    $now = (int) $workerNow;
    while (microtime(true) < (float) $start) usleep(10000);
    try {
        $user = new AuthenticatedUser($owner);
        $lists = new ListService($database, $limiter);
        switch ($mode) {
            case 'egress':
                $_SERVER['REMOTE_ADDR'] = '192.0.2.' . $name;
                $gate = new ProviderAdmission($limiter);
                $gate->forAccount($owner . '-' . $name, static fn () => $gate->admit('api.themoviedb.org'));
                break;
            case 'retry-lock':
                echo "ready\n";
                fflush(STDOUT);
                $limiter->admit(['provider_minute' => 'retry-lock']);
                break;
            case 'board':
                (new TierListService($database, $limiter))->create($user, ['title' => $name], $name);
                break;
            case 'list':
                $lists->create($user, ['title' => $name]);
                break;
            case 'membership':
                $lists->addItem($user, $argv[6], ['userMediaId' => $argv[7]]);
                break;
            case 'library':
                $library = new LibraryService($database, new class implements MediaResolver {
                    public function resolve(string $source, string $mediaType, string $sourceId): array
                    {
                        throw new RuntimeException('The quota fixture must never use a provider.');
                    }
                }, $limiter);
                $library->add($user, ['media' => (object) [
                    'source' => 'google-books', 'mediaType' => 'book', 'sourceId' => $argv[6],
                ]]);
                break;
            default:
                throw new RuntimeException('Unexpected fixture command.');
        }
        echo 'created';
    } catch (RateLimitExceeded $error) {
        echo $error->errorCode();
    } catch (ApiException $error) {
        echo $error->errorCode;
    }
    exit;
}

$pdo = $database->connect();
$insert = $pdo->prepare('INSERT INTO users (email, password_hash) VALUES (?, ?)');
$insert->execute(['limits-' . bin2hex(random_bytes(6)) . '@example.test', 'synthetic-only']);
$owner = new AuthenticatedUser($pdo->lastInsertId());
$gate = new ProviderAdmission($limiter);
$boardService = new TierListService($database, $limiter);
$clear = static function () use ($pdo): void {
    // De vaste klok in deze guard-test ligt jaren voorbij de andere fixtures.
    $pdo->exec('DELETE FROM rate_limit_counters WHERE window_start > 1999996000');
};
$_SERVER['REMOTE_ADDR'] = '192.0.2.10';
$clear();
try {
    $admitted = array_count_values(parallelProtection('egress', $owner->id));
    requireProtection($admitted === ['created' => 6, 'provider_capacity' => 2]
        || $admitted === ['provider_capacity' => 2, 'created' => 6], 'Eight workers must share one six-start allowance.');
    $now++;
    try {
        $gate->forAccount($owner->id, static fn () => $gate->admit('api.themoviedb.org'));
        throw new RuntimeException('Crossing a fixed boundary doubled the provider burst.');
    } catch (RateLimitExceeded $error) {
        requireProtection($error->shared && $error->retryAfter === 5, 'The staggered bucket should yield the next viable retry.');
    }

    $now = (intdiv($now, 60) + 1) * 60;
    $interactive = static fn (?string $account) => $gate->forAccount($account, static fn () => $gate->admit('api.rawg.io'));
    $bulk = static fn (string $account) => $gate->forAccount($account, static fn () => $gate->admit('api.rawg.io'), import: true);
    $personalBlock = static function (Closure $attempt): void {
        try {
            $attempt();
            throw new RuntimeException('Client unexpectedly received another admission.');
        } catch (RateLimitExceeded $error) {
            requireProtection(!$error->shared, 'Same network or account exhaustion must be personal.');
        }
    };
    for ($window = 0; $window < 6; $window++) {
        if ($window < 4) {
            $interactive(null);
            $interactive(null);
            $personalBlock(static fn () => $interactive(null));
            $interactive($owner->id);
            $personalBlock(static fn () => $interactive('another-account'));
            $personalBlock(static fn () => $interactive(null));
        }
        $bulk($owner->id);
        $personalBlock(static fn () => $bulk('another-account'));
        if ($window < 5) $now += 10;
    }
    $personalBlock(static fn () => $interactive('another-account'));
    $personalBlock(static fn () => $interactive(null));
    $_SERVER['REMOTE_ADDR'] = '192.0.2.20';
    $interactive('independent-client');
    $bulk('independent-client');

    $now += 70;
    $interactive($owner->id);
    try {
        $gate->forAccount($owner->id, static fn () => $gate->admit('api.rawg.io',
            static fn () => throw new RuntimeException('synthetic unstarted transfer')));
        throw new RuntimeException('The forced setup failure did not run.');
    } catch (RuntimeException $error) {
        requireProtection($error->getMessage() === 'synthetic unstarted transfer', 'Unexpected setup outcome.');
    }
    $_SERVER['REMOTE_ADDR'] = '192.0.2.22';
    $interactive($owner->id);
    $interactive($owner->id);
    $personalBlock(static fn () => $interactive($owner->id));

    $policy = 'provider_minute';
    $start = intdiv($now, 60) * 60;
    $key = [$policy, hash_hmac('sha256', $policy . ':retry-lock', str_repeat('synthetic-', 4)), $start];
    $pdo->prepare('INSERT INTO rate_limit_counters VALUES (?, ?, ?, 0, ?)')->execute([
        ...$key, gmdate('Y-m-d H:i:s', $start + 60),
    ]);
    $pdo->beginTransaction();
    $lock = $pdo->prepare('SELECT request_count FROM rate_limit_counters
        WHERE policy = ? AND subject_hash = ? AND window_start = ? FOR UPDATE');
    $lock->execute($key);
    $lock->fetchColumn();
    $worker = proc_open([PHP_BINARY, __FILE__, 'retry-lock', $owner->id, 'left', '0', (string) $now],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    try {
        requireProtection(is_resource($worker), 'Could not start the contention worker.');
        fclose($pipes[0]);
        requireProtection(trim((string) fgets($pipes[1])) === 'ready', 'The contention worker did not start.');
        usleep(1350000);
        $pdo->commit();
        requireProtection(trim(stream_get_contents($pipes[1])) === 'created',
            'A single lock timeout should retry successfully after rollback.');
        $lock->execute($key);
        requireProtection((int) $lock->fetchColumn() === 1, 'The recovered admission must be charged exactly once.');
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (is_resource($worker)) {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) fclose($pipe);
            }
            proc_close($worker);
        }
    }

    $now += 60;
    $elapsed = 0;
    $timed = new ProviderAdmission($limiter, static function () use (&$elapsed): int { return $elapsed; });
    $timed->forAccount($owner->id, static function () use (&$elapsed, $timed): void {
        $elapsed = 7250;
        requireProtection($timed->admit('www.googleapis.com') === 750, 'The transfer must use the remaining deadline.');
        $elapsed = 7975;
        try {
            $timed->admit('www.googleapis.com');
            throw new RuntimeException('The import deadline admitted another transfer.');
        } catch (ApiException $error) {
            requireProtection($error->errorCode === 'import_deferred', 'Deadline work must be resumable.');
        }
    }, import: true);

    $now += 60;
    $resolver = new class ($gate) implements MediaResolver {
        public int $calls = 0;
        public function __construct(private readonly ProviderAdmission $gate)
        {
        }
        public function resolve(string $source, string $mediaType, string $sourceId): array
        {
            $this->gate->admit('www.googleapis.com');
            $this->calls++;
            return ['source' => $source, 'mediaType' => $mediaType, 'sourceId' => $sourceId, 'title' => 'Fixture'];
        }
    };
    $prefix = 'quota-' . $owner->id . '-';
    $items = array_map(static fn (int $index): object => (object) [
        'media' => (object) ['source' => 'google-books', 'mediaType' => 'book', 'sourceId' => $prefix . $index],
        'userMedia' => (object) ['status' => 'reading', 'rating' => null, 'addedAt' => '2025-01-01T00:00:00Z'],
    ], range(1, 6));
    $library = new LibraryService($database, $resolver, $limiter);
    $import = new LibraryImportService($library, $gate);
    $partial = $import->import($owner, ['items' => array_slice($items, 0, 2)]);
    requireProtection($partial['summary']['imported'] === 1 && $partial['summary']['failed'] === 1
        && $partial['continuation']['indices'] === [1] && $partial['continuation']['reason'] === 'rate_limited'
        && $partial['results'][1]['status'] === 'failed',
        'A capped batch must leave legacy clients with failures and new clients with explicit pending indices.');
    $now += 60;
    $resumed = $import->import($owner, ['items' => array_slice($items, 0, 2)]);
    requireProtection($resumed['summary']['imported'] === 1 && $resumed['summary']['existing'] === 1
        && $resumed['summary']['failed'] === 0 && $resolver->calls === 2,
        'Retry must preserve completed rows without charging their provider budget.');

    // Maak een groot maar goedkoop testbestand met bestaande catalogusrecords.
    $seedMedia = $pdo->prepare(<<<'SQL'
INSERT INTO media (source, media_type, source_id, title, metadata)
SELECT 'google-books', 'book', CONCAT(?, seq), 'Fixture', '{}' FROM seq_3_to_5002
SQL);
    $seedMedia->execute([$prefix]);
    $legacy = array_map(static fn (int $index): object => (object) [
        'media' => (object) ['source' => 'google-books', 'mediaType' => 'book', 'sourceId' => $prefix . $index],
        'userMedia' => (object) ['status' => 'reading', 'rating' => null, 'addedAt' => '2025-01-01T00:00:00Z'],
    ], range(1, 120));
    foreach ([50, 50, 18] as $expected) {
        $reply = $import->import($owner, ['items' => $legacy]);
        requireProtection($reply['summary']['imported'] === $expected
            && ($reply['summary']['failed'] > 0) === ($expected !== 18),
            'An unchanged legacy request must advance without marking unfinished work complete.');
    }
    $retry = $import->import($owner, ['items' => $legacy]);
    requireProtection($retry['summary']['existing'] === 120 && $retry['summary']['failed'] === 0 && $resolver->calls === 2,
        'A completed 120-item legacy retry must be recognized without new writes or HTTP.');

    $pdo->prepare(<<<'SQL'
INSERT INTO user_media (user_id, media_id, status)
SELECT ?, id, 'reading' FROM media
WHERE source = 'google-books' AND source_id LIKE ? AND CAST(SUBSTRING(source_id, ?) AS UNSIGNED) BETWEEN 121 AND 4999
SQL)->execute([$owner->id, $prefix . '%', strlen($prefix) + 1]);

    $assertLast = static function (string $mode, array $values = []) use ($owner): void {
        $race = parallelProtection($mode, $owner->id, $values);
        sort($race);
        requireProtection($race === ['created', 'resource_limit'], 'One worker must win the last ' . $mode . ' slot.');
    };
    $assertLast('library', [[$prefix . '5000'], [$prefix . '5001']]);
    $remainingItem = clone $legacy[0];
    $remainingItem->media = clone $remainingItem->media;
    $remainingItem->media->sourceId = $prefix . '5002';
    $full = $import->import($owner, ['items' => [$legacy[0], $remainingItem]]);
    requireProtection($full['summary']['existing'] === 1 && $full['summary']['failed'] === 1
        && $full['continuation']['reason'] === 'resource_limit' && $full['continuation']['indices'] === [1],
        'An over-limit import must retain the existing entry and pause new growth.');
    $owned = $library->add($owner, ['media' => $legacy[0]->media]);
    requireProtection(!$owned['added'], 'A duplicate Library add must work at capacity.');
    $entryId = $owned['item']['userMedia']['id'];
    requireProtection($library->update($owner, $entryId, ['rating' => 7])['userMedia']['rating'] === 7.0,
        'Existing Library entries must remain editable at capacity.');

    $lists = new ListService($database, $limiter);
    $seedList = $pdo->prepare("INSERT INTO lists (user_id, title) VALUES (?, 'Fixture')");
    $listIds = [];
    for ($i = 0; $i < 99; $i++) {
        $seedList->execute([$owner->id]);
        $listIds[] = $pdo->lastInsertId();
    }
    $assertLast('list');
    $firstEntry = $pdo->prepare('SELECT id FROM user_media WHERE user_id = ? ORDER BY id LIMIT 2');
    $firstEntry->execute([$owner->id]);
    $entryIds = $firstEntry->fetchAll(PDO::FETCH_COLUMN);
    foreach (array_slice($listIds, 0, 4) as $index => $list) {
        $take = $index === 3 ? 4999 : 5000;
        $pdo->prepare("INSERT INTO list_items (list_id, user_media_id)
            SELECT ?, id FROM user_media WHERE user_id = ? ORDER BY id LIMIT $take")->execute([$list, $owner->id]);
    }
    $assertLast('membership', [[$listIds[4], (string) $entryIds[0]], [$listIds[4], (string) $entryIds[1]]]);
    requireProtection(!$lists->addItem($owner, $listIds[0], ['userMediaId' => (string) $entryIds[0]]),
        'An existing membership must be duplicate-safe at capacity.');
    $lists->removeItem($owner, $listIds[0], (string) $entryIds[0]);
    $lists->delete($owner, $listIds[0]);
    for ($i = 1; $i < 20; $i++) $limiter->admit(['collection_create_user' => $owner->id]);
    try {
        $lists->create($owner, ['title' => 'Limited']);
        throw new RuntimeException('Custom List creation bypassed the account limit.');
    } catch (RateLimitExceeded $error) {
        requireProtection(!$error->shared && $error->retryAfter > 0, 'Collection creation must return a personal retry.');
    }
    $now += 3600;
    $library->delete($owner, $entryId);

    $existing = $boardService->create($owner, ['title' => 'Original'], 'original')['board'];
    $limits = require dirname(__DIR__) . '/config/resource_limits.php';
    $seed = $pdo->prepare("INSERT INTO tier_lists (user_id, title, allowed_types) VALUES (?, 'Synthetic', 'movie')");
    for ($i = 1; $i < $limits['boards'] - 1; $i++) $seed->execute([$owner->id]);
    $boards = parallelProtection('board', $owner->id);
    sort($boards);
    requireProtection($boards === ['created', 'resource_limit'], 'Only one concurrent board creation may take the last slot.');

    $seed->execute([$owner->id]);
    $retry = $boardService->create($owner, ['title' => 'Original'], 'original');
    requireProtection(!$retry['created'] && $retry['board'] === $existing, 'An over-quota board retry must stay idempotent.');
    $png = coverPng();
    $cover = $boardService->saveCover($owner, $existing['id'], 1, $png);
    $lastBoard = (string) $pdo->lastInsertId();
    $pdo->prepare(<<<'SQL'
INSERT INTO tier_list_covers (list_id, cover_id, mode, revision, content_hash, sources, png)
SELECT id, LPAD(HEX(id), 32, '0'), 'automatic', revision, UNHEX(SHA2(CONCAT('fixture-', id), 256)), '', ?
FROM tier_lists WHERE user_id = ? AND id NOT IN (?, ?)
SQL)->execute([$png, $owner->id, $existing['id'], $lastBoard]);
    requireProtection($boardService->saveCover($owner, $existing['id'], 1, $png) === $cover,
        'Replaying a stored cover must work at capacity.');
    try {
        $boardService->saveCover($owner, $lastBoard, 1, $png);
        throw new RuntimeException('Cover growth exceeded the account capacity.');
    } catch (ApiException $error) {
        requireProtection($error->errorCode === 'cover_limit', 'A new cover must report the capacity limit.');
    }

    $saved = $boardService->save($owner, $existing['id'], static function () use ($existing): array {
        return [
            'title' => 'Edited at capacity', 'description' => $existing['description'],
            'allowedTypes' => $existing['allowedTypes'], 'revision' => $existing['revision'],
            'tiers' => array_map(static fn (array $tier): object => (object) [
                'key' => $tier['key'], 'name' => $tier['name'], 'color' => $tier['color'], 'items' => [],
            ], $existing['tiers']),
            'unranked' => [],
        ];
    });
    requireProtection($saved['title'] === 'Edited at capacity', 'Quota must allow edits on an existing board.');
    $boardService->delete($owner, $saved['id'], static fn (): array => ['revision' => $saved['revision']]);
    echo "Provider and resource protection checks passed (guarded MariaDB, independent workers, no HTTP).\n";
} finally {
    $clear();
    $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$owner->id]);
    $pdo->prepare("DELETE FROM media WHERE source = 'google-books' AND source_id LIKE ?")->execute(['quota-' . $owner->id . '-%']);
}
