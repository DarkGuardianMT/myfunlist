<?php

declare(strict_types=1);

use MyFunList\Auth\AuthenticatedUser;
use MyFunList\Config;
use MyFunList\Http\ApiException;
use MyFunList\Infrastructure\Database;
use MyFunList\Infrastructure\ListRepository;
use MyFunList\Infrastructure\ListShareRepository;
use MyFunList\Infrastructure\MediaRepository;
use MyFunList\Infrastructure\Migrations\MigrationRunner;
use MyFunList\Infrastructure\UserMediaRepository;
use MyFunList\Library\LibraryImportService;
use MyFunList\Library\LibraryService;
use MyFunList\Lists\ListSharingService;
use MyFunList\Lists\PublicListPreview;
use MyFunList\Provider\MediaResolver;
use MyFunList\Provider\OpenLibraryAccess;
use MyFunList\Provider\OpenLibraryMediaResolver;
use MyFunList\Provider\OpenLibraryPilot;
use MyFunList\Provider\OpenLibraryStateStore;
use MyFunList\Provider\ProviderException;
use MyFunList\Provider\ProviderHttpClient;
use MyFunList\TierLists\TierListMediaPreparation;
use MyFunList\TierLists\TierListService;

require dirname(__DIR__) . '/config/environment.php';
require __DIR__ . '/support/database.php';
require __DIR__ . '/support/open_library_pdo.php';
require __DIR__ . '/support/tier_list_covers.php';

$config = Config::database();
assertSafeTestDatabase($config, $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV'));
$database = new Database();
$connection = $database->connect();
if ($connection->query('SELECT DATABASE()')->fetchColumn() !== 'myfunlist_test') {
    throw new RuntimeException('Wrong test database.');
}
$service = new TierListService($database);

function draft(int $revision, array $unranked = [], string $title = 'Saved board'): array
{
    return ['title' => $title, 'description' => null, 'allowedTypes' => ['movie', 'tv', 'book', 'game'],
        'revision' => $revision, 'tiers' => [(object) ['key' => 'top', 'name' => 'Top', 'color' => 'Lime', 'items' => []]],
        'unranked' => array_map(static fn (array $item): object => (object) $item, $unranked)];
}

function awaitRelease(string $barrier, string $title): void
{
    if (!touch($barrier . '-' . $title)) throw new RuntimeException('Could not signal fixture readiness.');
    $deadline = microtime(true) + 10;
    while (!is_file($barrier)) {
        if (microtime(true) > $deadline) throw new RuntimeException('Worker did not receive its release signal.');
        usleep(1000);
        clearstatcache(true, $barrier);
    }
}

final class PreparationFixtureResolver implements MediaResolver
{
    public function __construct(private readonly string $title, private readonly ?string $barrier = null)
    {
    }

    public function resolve(string $source, string $mediaType, string $sourceId): array
    {
        if ($this->barrier !== null) awaitRelease($this->barrier, $this->title);
        return ['source' => $source, 'mediaType' => $mediaType, 'sourceId' => $sourceId, 'title' => $this->title];
    }
}

if (($argv[1] ?? null) === '--race-prepare') {
    [$script, $mode, $userId, $id, $barrier, $title, $sourceId] = $argv;
    $preparation = new TierListMediaPreparation($database, new PreparationFixtureResolver($title, $barrier), OpenLibraryAccess::fromEnvironment());
    $card = $preparation->prepare(new AuthenticatedUser($userId), $id, static fn (): array =>
        ['source' => 'google-books', 'mediaType' => 'book', 'sourceId' => $sourceId]);
    echo json_encode($card, JSON_THROW_ON_ERROR);
    exit;
}

if (($argv[1] ?? null) === '--race-save') {
    [$script, $mode, $userId, $id, $barrier, $title] = $argv;
    awaitRelease($barrier, $title);
    try {
        $board = $service->save(new AuthenticatedUser($userId), $id, static fn (): array => draft(1, title: $title));
        echo 'saved:', $board['title'];
    } catch (ApiException $exception) {
        echo $exception->errorCode;
    }
    exit;
}

if (($argv[1] ?? null) === '--race-cover') {
    [$script, $mode, $userId, $id, $barrier, $side] = $argv;
    awaitRelease($barrier, $side);
    $user = new AuthenticatedUser($userId);
    try {
        if ($side === 'Left') {
            $service->save($user, $id, static fn (): array => draft(1, title: 'Reordered'));
            echo 'saved';
        } else {
            $service->saveCover($user, $id, 1, coverPng());
            echo 'uploaded';
        }
    } catch (ApiException $exception) {
        echo $exception->errorCode;
    }
    exit;
}

if (($argv[1] ?? null) === '--race-custom-cover') {
    [$script, $mode, $userId, $id, $barrier, $side, $left, $right] = $argv;
    awaitRelease($barrier, $side);
    [$action, $revision, $targetId, $targetOwner] = array_pad(explode(':', $side === 'Left' ? $left : $right), 4, $userId);
    $user = new AuthenticatedUser($targetOwner);
    try {
        match ($action) {
            'auto' => $service->saveCover($user, $targetId, (int) $revision, coverPng()),
            'upload' => $service->updateCustomCover($user, $targetId, (int) $revision, coverPng()),
            'reset' => $service->updateCustomCover($user, $targetId, (int) $revision, null),
            'save' => $service->save($user, $targetId, static fn (): array => draft((int) $revision, title: 'Raced Save')),
            'delete' => $service->delete($user, $targetId, static fn (): array => ['revision' => (int) $revision]),
        };
        echo $action;
    } catch (ApiException $error) {
        echo $error->errorCode;
    }
    exit;
}

$checks = 0;
function verify(bool $condition, string $message): void
{
    $GLOBALS['checks']++;
    if (!$condition) throw new RuntimeException($message);
}

function rejected(callable $write, string $message): void
{
    try {
        $write();
    } catch (PDOException $exception) {
        verify($exception->getCode() === '23000', $message);
        return;
    }
    throw new RuntimeException($message);
}

function expectCoverError(string $code, callable $operation): void
{
    try {
        $operation();
    } catch (ApiException $error) {
        verify($error->errorCode === $code && $error->status === ($code === 'cover_storage_unavailable' ? 503 : 409),
            'Cover write must report the expected controlled quota or storage error.');
        return;
    }
    throw new RuntimeException("Cover write unexpectedly succeeded instead of $code.");
}

function race(string $action, string $user, string $board, string $barrier, array $extra = []): array
{
    global $processes;
    foreach (['Left', 'Right'] as $title) {
        $proc = proc_open([PHP_BINARY, __FILE__, $action, $user, $board, $barrier, $title, ...$extra],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) throw new RuntimeException('Could not start a test worker.');
        $processes[] = [$proc, $pipes];
    }
    $deadline = microtime(true) + 15;
    foreach (['Left', 'Right'] as $title) {
        while (!is_file($barrier . '-' . $title)) {
            if (microtime(true) > $deadline) throw new RuntimeException('Test worker did not reach the synchronization point.');
            usleep(1000);
            clearstatcache(true, $barrier . '-' . $title);
        }
    }
    if (!touch($barrier)) throw new RuntimeException('Could not release the test workers.');
    $outcomes = [];
    foreach ($processes as $index => [$proc, $pipes]) {
        do {
            $status = proc_get_status($proc);
            if (!$status['running']) break;
            usleep(1000);
        } while (microtime(true) < $deadline);
        if ($status['running']) throw new RuntimeException('A test worker timed out.');
        $outcomes[] = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        unset($processes[$index]);
        verify($status['exitcode'] === 0 && $stderr === '', 'A test worker did not complete cleanly.');
    }
    return $outcomes;
}

$runner = new MigrationRunner($connection, dirname(__DIR__) . '/database/migrations', 'myfunlist_test');
$runner->migrate();
verify($runner->status()['006_create_tier_lists'] === 'applied', 'Migration 006 must be recorded.');
verify($runner->status()['007_add_tier_list_custom_media'] === 'applied', 'Migration 007 must be recorded.');
$target = $connection->query('SELECT VERSION()')->fetchColumn();
$suffix = bin2hex(random_bytes(8));
$users = [];
$mediaIds = [];
$processes = [];
$barrier = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mfl-tier-list-race-' . $suffix;
$prepareBarrier = $barrier . '-prepare';
$coverBarrier = $barrier . '-cover';
$customBarriers = [];
$raceSourceId = 'Preparation-' . $suffix;
$badSourceId = 'Invalid-' . $suffix;
$editionId = 'OL' . random_int(100000000, 999999999) . 'M';
$catalogue = new MediaRepository($connection);
$preparedIdentities = [['google-books', 'book', $raceSourceId], ['google-books', 'book', $badSourceId],
    ['open-library', 'book', $editionId]];
foreach ($preparedIdentities as $identity) {
    if ($catalogue->findByIdentity(...$identity) !== null) throw new RuntimeException('Disposable test identity already exists.');
}
try {
    $insertUser = $connection->prepare('INSERT INTO users (email, password_hash) VALUES (?, ?)');
    foreach (['owner', 'other'] as $value) {
        $insertUser->execute(["tier-list-{$value}-{$suffix}@example.test", 'synthetic-unused-hash']);
        $users[] = $connection->lastInsertId();
    }
    [$owner, $other] = array_map(static fn (string $id): AuthenticatedUser => new AuthenticatedUser($id), $users);
    $identities = [];
    for ($index = 0; $index < 100; $index++) {
        $sourceId = "Tier-{$suffix}-{$index}";
        $mediaIds[] = $catalogue->create('google-books', 'book', $sourceId, 'Fixture ' . $index, []);
        $identities[] = ['source' => 'google-books', 'mediaType' => 'book', 'sourceId' => $sourceId];
    }
    $settings = ['title' => 'Board'];
    $created = $service->create($owner, $settings, 'same-key');
    $boardId = $created['board']['id'];
    $retry = $service->create($owner, $settings, 'same-key');
    $foreign = $service->create($other, $settings, 'same-key');
    verify($created['created'] && !$retry['created'] && $retry['board'] === $created['board']
        && $foreign['created'], 'The database must enforce owner-scoped creation retries.');
    $foreignId = $foreign['board']['id'];
    verify($service->all($owner, [])['boards'][0]['id'] === $boardId, 'Owner list must exclude the foreign board.');
    try {
        $service->get($owner, $foreignId);
        throw new RuntimeException('A foreign board was readable.');
    } catch (ApiException $exception) {
        verify($exception->status === 404, 'A foreign board must be missing to other users.');
    }

    $save = $service->save($owner, $boardId, static fn (): array => draft(1, $identities));
    verify($save['revision'] === 2 && array_column($save['unranked'], 'sourceId') === array_column($identities, 'sourceId'),
        '100 exact catalogue identities must round-trip in order.');
    $entry = $connection->prepare("INSERT INTO user_media (user_id, media_id, status) VALUES (?, ?, 'want-to-read')");
    $entry->execute([$owner->id, $mediaIds[0]]);
    $connection->prepare('DELETE FROM user_media WHERE user_id = ? AND media_id = ?')->execute([$owner->id, $mediaIds[0]]);
    verify($service->get($owner, $boardId) === $save, 'Library removal must leave the board unchanged.');
    $wrongCase = array_replace($identities[0], ['sourceId' => strtolower($identities[0]['sourceId'])]);
    try {
        $service->save($owner, $boardId, static fn (): array => draft(2, [$wrongCase]));
        throw new RuntimeException('A case mismatch resolved to media.');
    } catch (ApiException $exception) {
        verify($exception->errorCode === 'unknown_media' && $service->get($owner, $boardId) === $save,
            'A case mismatch must leave the original aggregate unchanged.');
    }

    $insert = $connection->prepare('INSERT INTO tier_list_items (list_id, tier_key, media_id, position) VALUES (?, ?, ?, ?)');
    rejected(static fn () => $insert->execute([$foreignId, 'top', $mediaIds[0], 0]), 'Cross-board tier links must be rejected.');
    rejected(static fn () => $insert->execute([$boardId, 'top', $mediaIds[0], 0]), 'Duplicate media IDs must be rejected across lanes.');
    rejected(static fn () => $connection->prepare('DELETE FROM media WHERE id = ?')->execute([$mediaIds[0]]),
        'The catalogue must retain referenced media.');
    $incompatibleTier = $connection->prepare('INSERT INTO tier_list_tiers (list_id, tier_key, name, color, position) VALUES (?, ?, ?, ?, ?)');
    rejected(static fn () => $incompatibleTier->execute([$boardId, 'past-limit', 'Past limit', 'Slate', 13]),
        'Ranked tier positions must be bounded.');

    $service->delete($owner, $boardId, static fn (): array => ['revision' => 2]);
    foreach (['tier_list_tiers', 'tier_list_items'] as $table) {
        $count = $connection->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE list_id = ?');
        $count->execute([$boardId]);
        verify((int) $count->fetchColumn() === 0, 'Deleting a board must cascade its membership.');
    }
    verify($catalogue->findById($mediaIds[0]) !== null && $service->get($other, $foreignId) === $foreign['board'],
        'Board deletion must retain shared media and other boards.');

    $raceId = $service->create($owner, ['title' => 'Race'], null)['board']['id'];
    $outcomes = race('--race-save', $owner->id, $raceId, $barrier);
    sort($outcomes);
    $saveRaceWinner = $service->get($owner, $raceId);
    verify($outcomes === ['revision_conflict', 'saved:' . $saveRaceWinner['title']] && $saveRaceWinner['revision'] === 2,
        'Exactly one concurrent save may write the aggregate at the same revision.');
    $coverRaceId = $service->create($owner, ['title' => 'Cover race'], null)['board']['id'];
    [$saveResult, $uploadResult] = race('--race-cover', $owner->id, $coverRaceId, $coverBarrier);
    $current = $service->get($owner, $coverRaceId);
    verify($saveResult === 'saved' && in_array($uploadResult, ['uploaded', 'revision_conflict'], true)
        && $current['revision'] === 2 && $current['coverId'] === null,
        'An overlapping upload of the older ranking must not survive the newer save.');
    $baseChecks = $checks;

    $runCoverRace = static function (string $left, string $right) use ($owner, $barrier, &$customBarriers): array {
        $raceBarrier = $barrier . '-custom-cover-' . count($customBarriers);
        $customBarriers[] = $raceBarrier;
        $outcomes = race('--race-custom-cover', $owner->id, '0', $raceBarrier, [$left, $right]);
        sort($outcomes);
        return $outcomes;
    };
    $coverBoard = $service->create($owner, ['title' => 'Private cover races'], null)['board']['id'];
    $first = $runCoverRace("upload:1:$coverBoard", "upload:1:$coverBoard");
    $current = $service->get($owner, $coverBoard);
    verify($first === ['revision_conflict', 'upload'] && $current['revision'] === 2 && $current['coverMode'] === 'custom',
        'Concurrent custom uploads from one revision must commit one cover.');
    $save = $service->save($owner, $coverBoard, static function () use ($identities): array {
        $change = draft(2, title: 'Retitled');
        $change['description'] = 'Edited description';
        $change['tiers'][0]->items = [(object) $identities[0]];
        return $change;
    });
    verify($save['revision'] === 3 && $save['coverId'] === $current['coverId'] && $save['coverMode'] === 'custom',
        'Ranking, tier and details changes must keep the custom cover.');
    $legacy = $connection->prepare('SELECT c.cover_id FROM tier_list_covers c JOIN tier_lists l
        ON l.id = c.list_id AND l.revision = c.revision WHERE l.id = ?');
    $legacy->execute([$coverBoard]);
    verify($legacy->fetchColumn() === false, 'Older revision-matching readers must never expose the custom reference.');
    $resetRace = $runCoverRace("upload:3:$coverBoard", "reset:3:$coverBoard");
    $current = $service->get($owner, $coverBoard);
    verify(in_array($resetRace, [['reset', 'revision_conflict'], ['revision_conflict', 'upload']], true)
        && $current['revision'] === 4 && $current['coverMode'] === (in_array('reset', $resetRace, true) ? 'automatic' : 'custom'),
        'A reset racing an upload must have one revision winner and the matching mode.');
    $autoRace = $runCoverRace("auto:4:$coverBoard", "upload:4:$coverBoard");
    $current = $service->get($owner, $coverBoard);
    verify(in_array($autoRace, [['auto', 'upload'], ['revision_conflict', 'upload']], true)
        && $current['revision'] === 5 && $current['coverMode'] === 'custom', 'Automatic work must yield to the custom cover.');
    $boardSaveRace = $runCoverRace("save:5:$coverBoard", "upload:5:$coverBoard");
    $current = $service->get($owner, $coverBoard);
    verify(in_array($boardSaveRace, [['revision_conflict', 'save'], ['revision_conflict', 'upload']], true)
        && $current['revision'] === 6 && $current['coverMode'] === 'custom'
        && ($current['title'] === 'Raced Save') === in_array('save', $boardSaveRace, true),
        'Board Save and custom replacement must respect the same revision.');
    $deleteRace = $runCoverRace("delete:6:$coverBoard", "upload:6:$coverBoard");
    if ($deleteRace === ['revision_conflict', 'upload']) {
        $service->delete($owner, $coverBoard, static fn (): array => ['revision' => 7]);
    } else {
        verify($deleteRace === ['delete', 'tier_list_not_found'], 'An upload after board deletion must return missing.');
    }
    $gone = $connection->prepare('SELECT COUNT(*) FROM tier_list_covers WHERE list_id = ?');
    $gone->execute([$coverBoard]);
    verify((int) $gone->fetchColumn() === 0, 'Deletion must cascade the custom PNG in either ordering.');

    $limits = require dirname(__DIR__) . '/config/resource_limits.php';
    $maximumPng = maximumSizeCoverPng();
    $quotaBoards = [];
    for ($index = 0; $index <= $limits['custom_covers']; $index++) {
        $quotaBoards[] = $service->create($owner, ['title' => "Cover quota board $index"], null)['board']['id'];
    }
    foreach (array_slice($quotaBoards, 0, $limits['custom_covers'] - 1) as $quotaBoard) {
        $service->updateCustomCover($owner, $quotaBoard, 1, $maximumPng);
    }
    [$left, $right] = array_slice($quotaBoards, -2);
    $quotaRace = $runCoverRace("upload:1:$left", "upload:1:$right");
    verify($quotaRace === ['custom_cover_limit', 'upload'], 'Two boards must serialize admission to the last custom slot.');
    $total = $connection->prepare("SELECT COUNT(*), SUM(OCTET_LENGTH(c.png)) FROM tier_list_covers c
        JOIN tier_lists l ON l.id = c.list_id WHERE l.user_id = ? AND c.mode = 'custom'");
    $total->execute([$owner->id]);
    verify(array_map('intval', $total->fetch(PDO::FETCH_NUM)) ===
        [$limits['custom_covers'], $limits['custom_cover_bytes'] - strlen($maximumPng) + strlen(coverPng())],
        'The quota race must store only one additional PNG.');
    $last = $service->get($owner, $left)['coverMode'] === 'custom' ? $left : $right;
    $otherBoard = $last === $left ? $right : $left;
    $result = $service->updateCustomCover($owner, $last, 2, $maximumPng);
    $total->execute([$owner->id]);
    verify($result['revision'] === 3 && array_map('intval', $total->fetch(PDO::FETCH_NUM)) ===
        [$limits['custom_covers'], $limits['custom_cover_bytes']], 'Replacement may reach both exact quotas without consuming a second slot.');
    $seed = $connection->prepare("INSERT INTO tier_list_covers (list_id, cover_id, mode, revision, content_hash, sources, png)
        VALUES (?, ?, 'custom', 1, ?, '', ?)");
    $seed->execute([$otherBoard, bin2hex(random_bytes(16)), hash('sha256', $maximumPng, true), $maximumPng]);
    verify($service->updateCustomCover($owner, $otherBoard, 1, null)['coverMode'] === 'automatic'
        && $service->updateCustomCover($owner, $last, 3, null)['coverId'] === null,
        'Reset must remain available at and above both storage limits.');
    $customCoverChecks = $checks - $baseChecks;

    $globalBefore = $checks;
    $baseline = $connection->query("SELECT COALESCE(SUM(png_bytes), 0),
        COALESCE(SUM(CASE WHEN mode = 'custom' THEN png_bytes ELSE 0 END), 0) FROM tier_list_covers")->fetch(PDO::FETCH_NUM);
    $small = coverPng();
    $size = strlen($small);
    $setGlobal = static function (int $total, int $custom) use ($baseline): void {
        putenv('TIER_LIST_COVER_TOTAL_BYTES=' . ($baseline[0] + $total));
        putenv('TIER_LIST_COVER_CUSTOM_BYTES=' . ($baseline[1] + $custom));
    };
    $left = $service->create($owner, ['title' => 'Global cover left'], null)['board']['id'];
    $right = $service->create($other, ['title' => 'Global cover right'], null)['board']['id'];
    $spare = $service->create($other, ['title' => 'Global cover spare'], null)['board']['id'];
    $setGlobal($size, $size);
    try {
        $raceResult = $runCoverRace("auto:1:$left", "auto:1:$right:{$other->id}");
        verify($raceResult === ['auto', 'global_cover_capacity'], 'Only one of two accounts may use the last total bytes.');
        $winnerIsLeft = $service->get($owner, $left)['coverId'] !== null;
        [$winner, $winnerBoard, $loser, $loserBoard] = $winnerIsLeft ? [$owner, $left, $other, $right] : [$other, $right, $owner, $left];
        $original = $service->get($winner, $winnerBoard)['coverId'];
        verify($service->saveCover($winner, $winnerBoard, 1, $small)['coverId'] === $original,
            'An automatic retry must reuse the current cover at the exact global ceiling.');
        $converted = $service->updateCustomCover($winner, $winnerBoard, 1, $small);
        verify($converted['coverId'] !== $original && $converted['revision'] === 2,
            'Automatic to custom conversion at the total cap must count only the net change and exact custom bytes.');

        $setGlobal(2 * $size, $size);
        expectCoverError('global_cover_capacity', fn () => $service->updateCustomCover($loser, $loserBoard, 1, $small));
        $service->saveCover($loser, $loserBoard, 1, $small);
        expectCoverError('global_cover_capacity', fn () => $service->saveCover($other, $spare, 1, $small));
        $setGlobal(0, 0);
        expectCoverError('global_cover_capacity', fn () => $service->updateCustomCover($winner, $winnerBoard, 2, $maximumPng));
        verify($service->get($winner, $winnerBoard)['coverId'] === $converted['coverId'],
            'Rejecting growth above a reduced budget must keep the previous reference.');
        $sameSize = $service->updateCustomCover($winner, $winnerBoard, 2, $small);
        verify($sameSize['revision'] === 3 && $sameSize['coverId'] !== $converted['coverId'],
            'Equal-byte replacements must work while both budgets are exceeded.');

        $setGlobal(2 * $size, $size);
        $release = $runCoverRace("reset:3:$winnerBoard:{$winner->id}", "upload:1:$loserBoard:{$loser->id}");
        verify(in_array($release, [['global_cover_capacity', 'reset'], ['reset', 'upload']], true)
            && $service->get($winner, $winnerBoard)['coverId'] === null,
            'A reset racing another account replacement must always free its own bytes safely.');
        if (in_array('global_cover_capacity', $release, true)) {
            $service->updateCustomCover($loser, $loserBoard, 1, $small);
        }
        verify($service->get($loser, $loserBoard)['coverMode'] === 'custom',
            'A committed reset must free custom headroom for another board on retry.');

        $locker = $database->connect();
        $locker->beginTransaction();
        try {
            $locker->query('SELECT id FROM tier_list_cover_quota WHERE id = 1 FOR UPDATE')->fetchColumn();
            expectCoverError('cover_storage_unavailable', fn () => $service->saveCover($other, $spare, 1, $small));
            verify($service->get($other, $spare)['coverId'] === null, 'A lock timeout must leave the board unmodified.');
        } finally {
            $locker->rollBack();
        }
        $connection->exec('DELETE FROM tier_list_cover_quota WHERE id = 1');
        try {
            expectCoverError('cover_storage_unavailable', fn () => $service->saveCover($other, $spare, 1, $small));
            $service->delete($loser, $loserBoard, static fn (): array => ['revision' => 2]);
            verify($service->get($other, $spare)['coverId'] === null, 'Deletion must remain available when growth fails closed.');
        } finally {
            $connection->exec('INSERT INTO tier_list_cover_quota (id) VALUES (1)');
        }
        $after = $service->saveCover($other, $spare, 1, $small);
        verify($after['coverId'] !== null && (int) $connection->query('SELECT SUM(png_bytes) FROM tier_list_covers')->fetchColumn()
            === (int) $baseline[0] + $size, 'A recovered quota lock must see exact cascade and replacement bytes.');
        $customLeft = $service->create($owner, ['title' => 'Global custom left'], null)['board']['id'];
        $customRight = $service->create($other, ['title' => 'Global custom right'], null)['board']['id'];
        $setGlobal(3 * $size, $size);
        $customRace = $runCoverRace("upload:1:$customLeft", "upload:1:$customRight:{$other->id}");
        verify($customRace === ['global_cover_capacity', 'upload'],
            'Only one account may use the last global custom bytes even with total capacity available.');
        putenv('TIER_LIST_COVER_TOTAL_BYTES=invalid');
        expectCoverError('cover_storage_unavailable', fn () =>
            $service->updateCustomCover($other, $spare, 1, $small));
    } finally {
        putenv('TIER_LIST_COVER_TOTAL_BYTES');
        putenv('TIER_LIST_COVER_CUSTOM_BYTES');
    }
    $globalCoverChecks = $checks - $globalBefore;
    $preparationBefore = $checks;

    $entry->execute([$other->id, $mediaIds[0]]);
    $entryId = $connection->lastInsertId();
    $connection->prepare("INSERT INTO lists (user_id,title) VALUES (?,'Preparation fixture')")->execute([$other->id]);
    $listId = $connection->lastInsertId();
    $connection->prepare('INSERT INTO list_items (list_id,user_media_id) VALUES (?,?)')->execute([$listId, $entryId]);
    $personal = [];
    foreach (['user_media', 'lists', 'list_items', 'tier_list_items'] as $table) {
        $personal[$table] = $connection->query("SELECT * FROM $table")->fetchAll();
    }
    $outcomes = race('--race-prepare', $owner->id, $raceId, $prepareBarrier, [$raceSourceId]);
    $prepared = $catalogue->findByIdentity('google-books', 'book', $raceSourceId);
    verify($prepared !== null, 'Concurrent preparation must persist a catalogue row.');
    $expected = ['source' => 'google-books', 'mediaType' => 'book', 'sourceId' => $raceSourceId,
        'title' => $prepared['title'], 'artworkImage' => null];
    verify($outcomes[0] === $outcomes[1] && json_decode($outcomes[0], true, 512, JSON_THROW_ON_ERROR) === $expected,
        'Concurrent callers must receive the same committed catalogue identity and metadata.');

    $trigger = 'tier_prepare_fixture_' . $suffix;
    $connection->exec("CREATE TRIGGER $trigger BEFORE INSERT ON media FOR EACH ROW SET NEW.title = IF(NEW.source_id = "
        . $connection->quote($badSourceId) . ", '', NEW.title)");
    try {
        $preparation = new TierListMediaPreparation($database, new PreparationFixtureResolver('Valid'), OpenLibraryAccess::fromEnvironment());
        try {
            $preparation->prepare($owner, $raceId, static fn (): array =>
                ['source' => 'google-books', 'mediaType' => 'book', 'sourceId' => $badSourceId]);
            throw new RuntimeException('Invalid stored metadata was accepted.');
        } catch (ProviderException $exception) {
            verify($exception->status === 502 && $catalogue->findByIdentity('google-books', 'book', $badSourceId) === null,
                'A real failure after insert must roll back the uncommitted catalogue row.');
        }
    } finally {
        $connection->exec("DROP TRIGGER $trigger");
    }

    $_ENV['OPEN_LIBRARY_PILOT_ENABLED'] = 'true';
    $_ENV['OPEN_LIBRARY_PUBLIC_ACCESS_ENABLED'] = 'false';
    $_ENV['OPEN_LIBRARY_TESTER_USER_IDS'] = $owner->id;
    $_SERVER['REMOTE_ADDR'] = '192.0.2.20';
    $budget = new OpenLibraryTestPDO();
    $budget->now = 1000;
    $state = $budget->state();
    $cacheKey = str_repeat('a', 64);
    $state['cache'][$cacheKey] = ['expiresAt' => 1050, 'data' => ['provider' => 'open-library', 'items' => [[
        'provider' => 'open-library', 'workId' => 'OL101W', 'workTitle' => 'Fixture Work', 'cover' => null,
        'selectedEdition' => ['editionId' => $editionId, 'title' => 'Exact Edition', 'languageStatus' => 'match'],
    ]]]];
    $budget->raw = json_encode($state, JSON_THROW_ON_ERROR);
    $http = new class implements ProviderHttpClient {
        public function get(string $url, array $headers = []): array
        {
            throw new RuntimeException('Open Library preparation must never use upstream HTTP.');
        }
    };
    $pilot = new OpenLibraryPilot($http, true, true, new OpenLibraryStateStore(static fn (): PDO => $budget),
        'MyFunList (fixture@example.test)', str_repeat('fixture-', 8));
    $resolver = new OpenLibraryMediaResolver($pilot, static fn (string $id): ?array => $catalogue->findByIdentity('open-library', 'book', $id));
    $preparation = new TierListMediaPreparation($database, $resolver, OpenLibraryAccess::fromEnvironment());
    $identity = ['source' => 'open-library', 'mediaType' => 'book', 'sourceId' => $editionId];
    $budget->now = 1060;
    try {
        $preparation->prepare($owner, $raceId, static fn (): array => $identity);
        throw new RuntimeException('An expired snapshot resolved an Edition.');
    } catch (ApiException $exception) {
        verify($exception->status === 409 && $exception->errorCode === 'edition_unavailable'
            && $catalogue->findByIdentity('open-library', 'book', $editionId) === null, 'Expired Editions must require explicit search recovery.');
    }
    $state['cache'][$cacheKey]['expiresAt'] = 1100;
    $budget->raw = json_encode($state, JSON_THROW_ON_ERROR);
    $card = $preparation->prepare($owner, $raceId, static fn (): array => $identity);
    verify($card === $identity + ['title' => 'Exact Edition', 'artworkImage' => null]
        && $resolver->resolveDetail('open-library', 'book', $editionId)['details']->workId === 'OL101W',
        'A freshly trusted exact Edition must persist and expose only independent catalogue detail.');
    $budget->now = 1110;
    verify($preparation->prepare($owner, $raceId, static fn (): array => $identity) === $card
        && $service->get($owner, $raceId) === $saveRaceWinner, 'Persisted Edition reuse must leave the board unchanged.');
    foreach ($personal as $table => $expectedRows) {
        verify($connection->query("SELECT * FROM $table")->fetchAll() === $expectedRows, 'Preparation changed personal records.');
    }
    $preparationChecks = $checks - $preparationBefore;
    $beforeCustom = $checks;
    $customBoard = $service->create($owner, ['title' => 'Custom placement fixture'], null)['board']['id'];
    $privateTables = ['media', 'user_media', 'list_items'];
    $privateCounts = array_map(static fn (string $table) => $connection->query("SELECT COUNT(*) FROM $table")->fetchColumn(), $privateTables);
    $novel = ['source' => 'custom', 'mediaType' => 'book', 'sourceId' => '57e31a84-5088-4fb4-b87d-20d811ddc45d',
        'title' => 'A Fixture Web Novel', 'year' => 2024, 'artworkImage' => 'https://covers.example.test/novel.png'];
    $second = array_replace($novel, ['sourceId' => '37b5cc4c-edb4-44c2-ada9-5ead8e9be124', 'title' => 'Demo Game',
        'mediaType' => 'game', 'year' => null, 'artworkImage' => null]);
    $mixed = $service->save($owner, $customBoard, static fn (): array => draft(1, [$novel, $identities[0], $second]));
    verify($mixed['revision'] === 2 && $mixed['unranked'][0] === $novel && $mixed['unranked'][2] === $second
        && $mixed['unranked'][1]['sourceId'] === $identities[0]['sourceId']
        && (new TierListService($database))->get($owner, $customBoard) === $mixed,
        'A fresh connection must retrieve custom metadata and mixed order.');
    verify($service->all($owner, [])['boards'][0]['itemCount'] === 3, 'Board summaries must count custom placements.');
    foreach ([static fn () => $service->get($other, $customBoard),
        static fn () => $service->save($other, $customBoard, static fn (): array => draft(2, [$novel]))] as $operation) {
        try {
            $operation();
            throw new RuntimeException('Another account accessed private custom media.');
        } catch (ApiException $exception) {
            verify($exception->errorCode === 'tier_list_not_found', 'The whole custom aggregate is owner-scoped.');
        }
    }
    verify($service->get($other, $foreignId) === $foreign['board'], 'A different account sees its own board data only.');
    $insertCustom = $connection->prepare('INSERT INTO tier_list_items (list_id, tier_key, media_id, position, custom_id, custom_type, custom_title)'
        . ' VALUES (?, ?, ?, ?, ?, ?, ?)');
    rejected(static fn () => $insertCustom->execute([$customBoard, 'top', null, 0, $novel['sourceId'], 'movie', 'Duplicate']),
        'The database must reject a custom identity duplicated across lanes or media types.');
    rejected(static fn () => $insertCustom->execute([$customBoard, 'unranked', null, 1, 'b006abeb-5164-47be-b662-2948654ece8b', 'book', 'Wrong slot']),
        'Custom and provider placements must share a unique lane position.');
    rejected(static fn () => $insertCustom->execute([$customBoard, 'top', $mediaIds[1], 0, 'b006abeb-5164-47be-b662-2948654ece8b', 'book', 'Mixed references']),
        'A placement must reference either provider or custom media.');
    $edited = array_replace($novel, ['title' => 'A Fixture Adaptation', 'mediaType' => 'tv', 'year' => null, 'artworkImage' => null]);
    try {
        $service->save($owner, $customBoard, static fn (): array => draft(1, [$edited]));
        throw new RuntimeException('A stale custom edit was accepted.');
    } catch (ApiException $exception) {
        verify($exception->errorCode === 'revision_conflict' && $service->get($owner, $customBoard) === $mixed,
            'Stale custom edits cannot write metadata or order.');
    }
    $ordered = $service->save($owner, $customBoard, static function () use ($identities, $edited, $second): array {
        $payload = draft(2);
        $payload['tiers'][0]->items = [(object) $second, (object) $identities[0], (object) $edited];
        return $payload;
    });
    verify($ordered['revision'] === 3 && $ordered['unranked'] === []
        && array_column($ordered['tiers'][0]['items'], 'sourceId') === [$second['sourceId'], $identities[0]['sourceId'], $edited['sourceId']]
        && $ordered['tiers'][0]['items'][2] === $edited, 'A save must reorder and edit private placements together.');
    $afterRemoval = $service->save($owner, $customBoard, static fn (): array => draft(3, [$identities[0], $second]));
    verify($afterRemoval['unranked'][1] === $second && array_column($afterRemoval['unranked'], 'sourceId') === [$identities[0]['sourceId'], $second['sourceId']],
        'Removing one custom item must preserve the remaining media order.');
    $service->delete($owner, $customBoard, static fn (): array => ['revision' => 4]);
    $count = $connection->prepare('SELECT COUNT(*) FROM tier_list_items WHERE list_id = ?');
    $count->execute([$customBoard]);
    verify((int) $count->fetchColumn() === 0, 'Deleting a mixed board must cascade all placements and private metadata.');
    verify($privateCounts === array_map(static fn (string $table) => $connection->query("SELECT COUNT(*) FROM $table")->fetchColumn(), $privateTables),
        'Custom media must create no shared catalogue, Library or List records.');
    $beforeIgdb = $checks;
    $_ENV['IGDB_ENABLED'] = 'true';
    $_ENV['IGDB_TESTER_USER_IDS'] = '';
    $_ENV['IGDB_PUBLIC_DISPLAY_ENABLED'] = 'false';
    $gameId = (string) random_int(1000000000, 2147483647);
    $igdb = ['source' => 'igdb', 'mediaType' => 'game', 'sourceId' => $gameId];
    $rawg = array_replace($igdb, ['source' => 'rawg']);
    $cover = 'https://images.igdb.com/igdb/image/upload/t_cover_big/coFixture.jpg';
    $mediaIds[] = $igdbId = $catalogue->create('igdb', 'game', $gameId, 'Same game', [
        'gameType' => 'Port', 'parentGameId' => '35', 'platforms' => ['PC'], 'coverImage' => $cover, 'private' => 'hidden',
    ]);
    $mediaIds[] = $rawgId = $catalogue->create('rawg', 'game', $gameId, 'Same game', ['coverImage' => 'https://example.test/cover.jpg']);
    $rawgRecord = $catalogue->findById($rawgId);
    $resolver = new class implements MediaResolver {
        public array $queries = [];

        public function resolve(string $source, string $mediaType, string $sourceId): array
        {
            $this->queries[] = [$source, $mediaType, $sourceId];
            return ['source' => $source, 'mediaType' => $mediaType, 'sourceId' => $sourceId,
                'title' => 'Same game', 'gameType' => 'Main Game', 'platforms' => ['PC']];
        }
    };
    $library = new LibraryService($database, $resolver);
    $board = $service->create($owner, ['title' => 'Mixed catalogue'], null)['board']['id'];
    $deny = static function (callable $operation): void {
        try {
            $operation();
            throw new RuntimeException('An unavailable IGDB write was accepted.');
        } catch (ApiException $error) {
            verify($error->status === 422 && $error->errorCode === 'validation_error', 'Expected a controlled IGDB write rejection.');
        }
    };
    $deny(fn () => $library->add($owner, ['media' => (object) $igdb]));
    $_ENV['IGDB_TESTER_USER_IDS'] = $owner->id . ',' . $other->id;
    $deny(fn () => $service->save($owner, $board, static fn () => draft(1, [$igdb])));
    $deny(fn () => $preparation->prepare($owner, $board, static fn () => $igdb));
    $import = (new LibraryImportService($library))->import($owner, ['items' => [(object) [
        'media' => (object) $igdb, 'userMedia' => (object) ['status' => 'playing', 'rating' => 7, 'addedAt' => '2025-01-01T00:00:00Z'],
    ]]]);
    verify($import['summary']['failed'] === 1 && $catalogue->findOwnedIgdb($owner->id, $gameId) === null && $resolver->queries === [],
        'A cached identity must not permit unauthorized additions, direct preparation, import, placement or unowned detail.');
    $entries = new UserMediaRepository($connection);
    $first = $library->add($owner, ['media' => (object) $igdb]);
    $same = $library->add($owner, ['media' => (object) $igdb]);
    $entryId = $first['item']['userMedia']['id'];
    verify($first['added'] && !$same['added'] && $first['item'] === $same['item'] && $resolver->queries === [],
        'An authorized exact cached save must be idempotent and avoid provider resolution.');
    $otherBoard = $service->create($other, ['title' => 'Other catalogue board'], null)['board']['id'];
    $deny(fn () => $service->save($other, $otherBoard, static fn () => draft(1, [$igdb])));
    $_ENV['IGDB_TESTER_USER_IDS'] = $owner->id;
    $deny(fn () => $library->add($other, ['media' => (object) $igdb]));

    $variantId = (string) ((int) $gameId - 1);
    $variant = array_replace($igdb, ['sourceId' => $variantId]);
    $new = $library->add($owner, ['media' => (object) $variant]);
    $mediaIds[] = $catalogue->findByIdentity('igdb', 'game', $variantId)['id'];
    $sameNumber = $library->add($owner, ['media' => (object) $rawg]);
    verify($new['added'] && $sameNumber['added'] && $new['item']['media']['gameType'] === 'Main Game'
        && $new['item']['userMedia']['mediaKey'] === "igdb:game:$variantId"
        && $sameNumber['item']['userMedia']['mediaKey'] === "rawg:game:$gameId"
        && $resolver->queries === [['igdb', 'game', $variantId]],
        'New variants and cross-provider IDs must keep separate entries and use exact resolution only on misses.');
    $lists = new ListRepository($connection);
    $list = $lists->create($owner->id, 'Games', null);
    $lists->addItem($owner->id, $list, $entryId);
    $saved = $catalogue->findOwnedIgdb($owner->id, $gameId);
    verify($saved['coverImage'] === $cover && $saved['parentGameId'] === '35' && !isset($saved['private'])
        && $catalogue->findOwnedIgdb($other->id, $gameId) === null, 'Saved details must be owner-scoped and filtered.');
    $placement = $service->save($owner, $board, static fn () => draft(1, [$igdb]));
    verify($placement['revision'] === 2 && $placement['unranked'][0]['sourceId'] === $gameId,
        'An authorized owner can place the exact saved Library entry.');
    $deny(fn () => $service->saveCover($owner, $board, 2, coverPng()));
    $sharing = new ListSharingService($database);
    $shares = new ListShareRepository($connection);
    $neutral = ['mediaType' => 'game', 'source' => 'igdb', 'title' => 'Game', 'artworkImage' => null];
    foreach (['lists' => $list, 'tier-lists' => $board] as $kind => $id) {
        $token = $sharing->update($owner, $kind, $id, static fn () => ['visibility' => 'public'])['shareToken'];
        $items = $kind === 'lists' ? 'items' : 'unranked';
        $rows = $shares->publicPage($kind, $owner->id, null, 1);
        $_ENV['IGDB_PUBLIC_DISPLAY_ENABLED'] = 'false';
        verify($sharing->shared($kind, $token)[$items] === [$neutral] && PublicListPreview::cards($shares, $kind, $rows)[0]['artwork'] === [],
            'Public cards and profile previews must withhold unauthorized IGDB metadata and images.');
        $_ENV['IGDB_PUBLIC_DISPLAY_ENABLED'] = 'true';
        $public = $sharing->shared($kind, $token)[$items][0];
        verify($public['gameType'] === 'Port' && $public['artworkImage'] === $cover
            && !isset($public['sourceId']) && !isset($public['parentGameId'])
            && PublicListPreview::cards($shares, $kind, $rows)[0]['artwork'][0]['source'] === 'igdb',
            'Approved public cards preserve source and variant without exposing internal identities.');
    }
    $_ENV['IGDB_ENABLED'] = 'false';
    $deny(fn () => $library->add($owner, ['media' => (object) $igdb]));
    $deny(fn () => $service->save($owner, $board, static fn () => draft(2, [$igdb, $variant])));
    $updatedEntry = $library->update($owner, $entryId, ['rating' => 8.5, 'status' => 'completed']);
    verify($updatedEntry['userMedia']['rating'] === 8.5 && $updatedEntry['userMedia']['mediaKey'] === "igdb:game:$gameId"
        && !isset($updatedEntry['media']['coverImage']) && $entries->listForCustomList($owner->id, $list)[0]['media'] === $updatedEntry['media'],
        'Paused IGDB must retain Library management and Custom List membership without artwork requests.');
    $library->delete($owner, $entryId);
    $mixed = $service->save($owner, $board, static function () use ($igdb, $rawg): array {
        $draft = draft(2, [$rawg]);
        $draft['tiers'][0]->items = [(object) $igdb];
        return $draft;
    });
    verify($mixed['tiers'][0]['items'][0]['gameType'] === 'Port' && $mixed['tiers'][0]['items'][0]['artworkImage'] === null
        && $mixed['unranked'][0]['source'] === 'rawg' && $catalogue->findOwnedIgdb($owner->id, $gameId)['source'] === 'igdb'
        && $service->get($owner, $board) === $mixed, 'An existing IGDB placement survives Library deletion, reordering and reload.');
    $service->save($owner, $board, static fn () => draft(3, [$rawg]));
    $_ENV['IGDB_ENABLED'] = 'true';
    $deny(fn () => $service->save($owner, $board, static fn () => draft(4, [$rawg, $igdb])));
    verify($catalogue->findOwnedIgdb($owner->id, $gameId) === null && $catalogue->findById($rawgId) === $rawgRecord,
        'Removing the final IGDB placement must preserve an independent RAWG record with the same numeric ID.');
} finally {
    foreach ($processes as [$proc, $pipes]) {
        proc_terminate($proc);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
    }
    foreach ([$barrier, $prepareBarrier, $coverBarrier, ...$customBarriers] as $root) {
        foreach ([$root, $root . '-Left', $root . '-Right'] as $path) {
            if (is_file($path)) unlink($path);
        }
    }
    $deleteUser = $connection->prepare('DELETE FROM users WHERE id = ?');
    foreach ($users as $id) $deleteUser->execute([$id]);
    $deleteMedia = $connection->prepare('DELETE FROM media WHERE id = ?');
    foreach ($mediaIds as $id) $deleteMedia->execute([$id]);
    $deletePrepared = $connection->prepare('DELETE FROM media WHERE source = ? AND media_type = ? AND source_id = ?');
    foreach ($preparedIdentities as $identity) $deletePrepared->execute($identity);
}

echo "Tier Lists database checks passed ({$baseChecks} assertions; {$target}; isolated test database).\n";
echo "Tier Lists custom cover database checks passed ({$customCoverChecks} assertions; {$target}; isolated test database).\n";
echo "Tier Lists global cover database checks passed ({$globalCoverChecks} assertions; {$target}; isolated test database).\n";
echo "Tier Lists preparation database checks passed ({$preparationChecks} assertions; {$target}; isolated test database).\n";
echo 'Tier Lists custom media database checks passed (', $beforeIgdb - $beforeCustom, " assertions; {$target}; isolated test database).\n";
echo 'IGDB saved media checks passed (', $checks - $beforeIgdb, " assertions; {$target}; isolated test database).\n";
