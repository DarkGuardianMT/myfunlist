<?php

declare(strict_types=1);

use MyFunList\Auth\AuthenticatedUser;
use MyFunList\Config;
use MyFunList\Http\ApiException;
use MyFunList\Infrastructure\Database;
use MyFunList\Library\LibraryImportService;
use MyFunList\Library\LibraryService;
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

function parallelProtection(string $mode, string $owner): array
{
    $workers = [];
    $start = (string) (microtime(true) + 1);
    try {
        foreach (['left', 'right'] as $name) {
            $process = proc_open([PHP_BINARY, __FILE__, $mode, $owner, $name, $start],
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
    [, $mode, $owner, $name, $start] = $argv;
    while (microtime(true) < (float) $start) usleep(10000);
    if ($mode === 'egress') {
        $gate = new ProviderAdmission($limiter);
        $accepted = $gate->forAccount($owner, static function () use ($gate): int {
            $count = 0;
            for ($attempt = 0; $attempt < 4; $attempt++) {
                try {
                    $gate->admit('api.themoviedb.org');
                    $count++;
                } catch (RateLimitExceeded) {
                    break;
                }
            }
            return $count;
        });
        echo $accepted;
    } elseif ($mode === 'board') {
        try {
            (new TierListService($database, $limiter))->create(new AuthenticatedUser($owner), ['title' => $name], $name);
            echo 'created';
        } catch (ApiException $error) {
            echo $error->errorCode;
        }
    } else {
        throw new RuntimeException('Unexpected fixture command.');
    }
    exit;
}

$pdo = $database->connect();
$insert = $pdo->prepare('INSERT INTO users (email, password_hash) VALUES (?, ?)');
$insert->execute(['limits-' . bin2hex(random_bytes(6)) . '@example.test', 'synthetic-only']);
$owner = new AuthenticatedUser($pdo->lastInsertId());
$gate = new ProviderAdmission($limiter);
$boardService = new TierListService($database, $limiter);
$subject = ['tmdb', 'rawg', 'google-books', $owner->id];
$clear = static function () use ($pdo, $subject, $policies): void {
    $delete = $pdo->prepare('DELETE FROM rate_limit_counters WHERE policy = ? AND subject_hash = ? AND window_start > 1999996000');
    // Gebruik alleen de eigen synthetische telleridentiteiten.
    $secret = str_repeat('synthetic-', 4);
    foreach ($policies as $policy => $_) {
        foreach ($subject as $name) {
            $delete->execute([$policy, hash_hmac('sha256', $policy . ':' . $name, $secret)]);
        }
    }
};
$clear();
try {
    $admitted = parallelProtection('egress', $owner->id);
    requireProtection(array_sum($admitted) === 6, 'Concurrent workers must share one six-start allowance.');
    $now++;
    try {
        $gate->forAccount($owner->id, static fn () => $gate->admit('api.themoviedb.org'));
        throw new RuntimeException('Crossing a fixed boundary doubled the provider burst.');
    } catch (RateLimitExceeded $error) {
        requireProtection($error->retryAfter === 5, 'The staggered bucket should yield the next viable retry.');
    }

    $now += 60;
    for ($i = 0; $i < 4; $i++) $gate->admit('api.rawg.io');
    try {
        $gate->forAccount($owner->id, static fn () => $gate->admit('api.rawg.io'), import: true);
        throw new RuntimeException('Import exceeded the shared background slice.');
    } catch (RateLimitExceeded) {
        // De weigering mag niets afboeken van de twee gereserveerde plaatsen.
    }
    for ($i = 0; $i < 2; $i++) {
        $gate->forAccount($owner->id, static fn () => $gate->admit('api.rawg.io'));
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
    $partial = $import->import($owner, ['items' => $items]);
    requireProtection($partial['summary']['imported'] === 4 && $partial['summary']['failed'] === 2
        && $partial['continuation']['indices'] === [4, 5]
        && array_column(array_slice($partial['results'], 4), 'status') === ['failed', 'failed'],
        'A capped batch must leave legacy clients with failures and new clients with explicit pending indices.');
    $now += 60;
    $resumed = $import->import($owner, ['items' => $items]);
    requireProtection($resumed['summary']['imported'] === 2 && $resumed['summary']['existing'] === 4
        && $resumed['summary']['failed'] === 0 && $resolver->calls === 6,
        'Retry must preserve completed rows without charging their provider budget.');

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
