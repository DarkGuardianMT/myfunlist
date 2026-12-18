<?php

declare(strict_types=1);

use MyFunList\Auth\AccountMailWorker;
use MyFunList\Config;
use MyFunList\Domain\MediaRules;
use MyFunList\Infrastructure\Database;
use MyFunList\Infrastructure\MediaRepository;
use MyFunList\Infrastructure\Migrations\MigrationRunner;
use MyFunList\Infrastructure\Migrations\SchemaReadiness;
use MyFunList\RateLimit\RateLimiter;

require dirname(__DIR__) . '/config/environment.php';

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectConstraint(callable $operation, string $message): void
{
    try {
        $operation();
    } catch (PDOException $exception) {
        if ((string) $exception->getCode() === '23000') {
            return;
        }

        throw new RuntimeException($message, previous: $exception);
    }

    throw new RuntimeException($message);
}

require __DIR__ . '/support/database.php';
require __DIR__ . '/support/tier_list_covers.php';
$config = Config::database();
assertSafeTestDatabase($config, $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV'));
verify(
    $config['database'] === 'myfunlist_test'
        && in_array($config['host'], ['127.0.0.1', 'localhost'], true)
        && ($_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV')) === 'testing',
    'Schema tests may reset only the local myfunlist_test database.',
);

$connection = (new Database())->connect();
verify($connection->query('SELECT DATABASE()')->fetchColumn() === 'myfunlist_test',
    'The test connection selected the wrong database.');
verify($connection->query('SELECT @@session.time_zone')->fetchColumn() === '+00:00',
    'Database timestamps must use a UTC session.');

$wrongTargetRejected = false;
try {
    new MigrationRunner($connection, dirname(__DIR__) . '/database/migrations', 'myfunlist');
} catch (RuntimeException) {
    $wrongTargetRejected = true;
}
verify($wrongTargetRejected, 'Migration runner must reject a mismatched database name.');

$existing = $connection->query(<<<'SQL'
SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()
SQL)->fetchAll(PDO::FETCH_COLUMN);
verify(array_diff($existing, ['schema_migrations', 'users', 'media', 'user_media', 'lists', 'list_items',
    'rate_limit_counters', 'open_library_state', 'tier_lists', 'tier_list_tiers', 'tier_list_items',
    'tier_list_covers', 'tier_list_cover_quota', 'account_mail_queue', 'account_recovery_tokens', 'pending_signups']) === [],
    'The test database contains unexpected tables; refusing to reset it.');

$connection->exec('DROP TABLE IF EXISTS pending_signups');
$connection->exec('DROP TABLE IF EXISTS account_recovery_tokens');
$connection->exec('DROP TABLE IF EXISTS account_mail_queue');
$connection->exec('DROP TABLE IF EXISTS tier_list_covers');
$connection->exec('DROP TABLE IF EXISTS tier_list_cover_quota');
$connection->exec('DROP TABLE IF EXISTS tier_list_items');
$connection->exec('DROP TABLE IF EXISTS tier_list_tiers');
$connection->exec('DROP TABLE IF EXISTS tier_lists');
$connection->exec('DROP TABLE IF EXISTS open_library_state');
$connection->exec('DROP TABLE IF EXISTS rate_limit_counters');
$connection->exec('DROP TABLE IF EXISTS list_items');
$connection->exec('DROP TABLE IF EXISTS lists');
$connection->exec('DROP TABLE IF EXISTS user_media');
$connection->exec('DROP TABLE IF EXISTS media');
$connection->exec('DROP TABLE IF EXISTS users');
$connection->exec('DROP TABLE IF EXISTS schema_migrations');

$runner = new MigrationRunner(
    $connection,
    dirname(__DIR__) . '/database/migrations',
    $config['database'],
);
$versions = [
    '001_create_core_schema' => 'pending',
    '002_add_user_display_name' => 'pending',
    '003_create_custom_lists' => 'pending',
    '004_create_rate_limit_counters' => 'pending',
    '005_create_open_library_state' => 'pending',
    '006_create_tier_lists' => 'pending',
    '007_add_tier_list_custom_media' => 'pending',
    '008_add_list_sharing' => 'pending',
    '009_add_public_profiles' => 'pending',
    '010_add_community_discovery' => 'pending',
    '011_add_tier_list_covers' => 'pending',
    '012_add_user_session_version' => 'pending',
    '013_add_tier_list_cover_quota' => 'pending',
    '014_add_account_recovery' => 'pending',
    '015_create_pending_signups' => 'pending',
];
verify($runner->status() === $versions, 'Fresh migrations must be pending.');
function migrateFixtureThrough(PDO $connection, string $database, array $versions): array
{
    $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mfl-schema-' . bin2hex(random_bytes(8));
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('Could not create the isolated migration fixture directory.');
    }
    try {
        foreach ($versions as $version) {
            if (!copy(dirname(__DIR__) . '/database/migrations/' . $version . '.php', $directory . '/' . $version . '.php')) {
                throw new RuntimeException('Could not prepare the migration fixture.');
            }
        }
        return (new MigrationRunner($connection, $directory, $database))->migrate();
    } finally {
        foreach (glob($directory . '/*.php') ?: [] as $path) unlink($path);
        rmdir($directory);
    }
}

$previousVersions = array_slice(array_keys($versions), 0, 6);
verify(migrateFixtureThrough($connection, $config['database'], $previousVersions) === array_fill_keys($previousVersions, 'applied'),
    'Fresh migrations through 006 must apply once.');

$connection->exec("INSERT INTO users (email, password_hash) VALUES ('migration-fixture@example.test', 'fixture')");
$previousUser = $connection->lastInsertId();
$previousMedia = (new MediaRepository($connection))->create('google-books', 'book', 'MigrationFixture', 'Existing book', []);
$connection->prepare("INSERT INTO user_media (user_id, media_id, status) VALUES (?, ?, 'want-to-read')")->execute([$previousUser, $previousMedia]);
$previousEntry = $connection->lastInsertId();
$connection->prepare("INSERT INTO lists (user_id, title) VALUES (?, 'Existing list')")->execute([$previousUser]);
$previousList = $connection->lastInsertId();
$connection->prepare('INSERT INTO list_items (list_id, user_media_id) VALUES (?, ?)')->execute([$previousList, $previousEntry]);
$connection->prepare("INSERT INTO tier_lists (user_id, title, allowed_types, revision) VALUES (?, 'Existing board', 'book', 2)")->execute([$previousUser]);
$previousBoard = $connection->lastInsertId();
$connection->prepare("INSERT INTO tier_list_tiers (list_id, tier_key, name, color, position) VALUES
    (?, 'top', 'Top', 'Lime', 0), (?, 'unranked', 'Unranked', 'Slate', 12)")->execute([$previousBoard, $previousBoard]);
$connection->prepare("INSERT INTO tier_list_items (list_id, tier_key, media_id, position) VALUES (?, 'top', ?, 0)")->execute([$previousBoard, $previousMedia]);

$profileVersions = array_slice(array_keys($versions), 0, 9);
verify(migrateFixtureThrough($connection, $config['database'], $profileVersions) === array_fill_keys($previousVersions, 'already applied')
    + ['007_add_tier_list_custom_media' => 'applied', '008_add_list_sharing' => 'applied', '009_add_public_profiles' => 'applied'],
    'An existing 006 database must apply only migrations 007 through 009.');
$placement = $connection->prepare('SELECT i.*, b.revision FROM tier_list_items i JOIN tier_lists b ON b.id = i.list_id WHERE i.list_id = ?');
$placement->execute([$previousBoard]);
$row = $placement->fetch();
verify($row !== false && (string) $row['media_id'] === $previousMedia && $row['tier_key'] === 'top'
    && (int) $row['position'] === 0 && $row['custom_id'] === null && (int) $row['revision'] === 2,
    'Migration 007 must preserve existing provider placements and revisions.');
$membership = $connection->prepare('SELECT status FROM user_media WHERE user_id = ? AND media_id = ?');
$membership->execute([$previousUser, $previousMedia]);
verify($membership->fetchColumn() === 'want-to-read', 'Migration 007 must preserve existing Library entries.');
$sharing = $connection->prepare('SELECT l.title, l.visibility, l.share_token, li.user_media_id FROM lists l
    JOIN list_items li ON li.list_id = l.id WHERE l.id = ?');
$sharing->execute([$previousList]);
$list = $sharing->fetch();
verify($list !== false && $list['title'] === 'Existing list' && $list['visibility'] === 'private'
    && $list['share_token'] === null && (string) $list['user_media_id'] === $previousEntry,
    'Migration 008 must preserve Custom List memberships and make existing lists private.');
$sharing = $connection->prepare('SELECT visibility, share_token FROM tier_lists WHERE id = ?');
$sharing->execute([$previousBoard]);
verify($sharing->fetch() === ['visibility' => 'private', 'share_token' => null],
    'Migration 008 must make every existing Tier List private.');
expectConstraint(static fn () => $connection->prepare("UPDATE lists SET visibility = 'public' WHERE id = ?")->execute([$previousList]),
    'A shared list must have a share token.');
$existingProfile = $connection->prepare('SELECT username, biography, avatar_url, profile_visibility FROM users WHERE id = ?');
$existingProfile->execute([$previousUser]);
verify($existingProfile->fetch() === ['username' => null, 'biography' => null, 'avatar_url' => null, 'profile_visibility' => 'private'],
    'Migration 009 must retain existing users as Private without a username or profile data.');
foreach (["profile_visibility = 'public'", "username = 'bad-name'", "username = 'BadName'", "username = 'admin'"] as $invalidProfile) {
    expectConstraint(static fn () => $connection->prepare("UPDATE users SET $invalidProfile WHERE id = ?")->execute([$previousUser]),
        'The database must enforce valid usernames and require one on a Public profile.');
}
verify($connection->query("SELECT collation_name FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'username'")->fetchColumn() === 'ascii_general_ci',
    'The unique username column must use a case-insensitive collation.');

$connection->prepare("UPDATE users SET username = 'migration_reader', profile_visibility = 'public',
    created_at = '2020-01-01', updated_at = '2020-01-02' WHERE id = ?")->execute([$previousUser]);
$connection->prepare("UPDATE lists SET visibility = 'public', share_token = REPEAT('a', 64),
    created_at = '2020-01-01', updated_at = '2020-01-02' WHERE id = ?")->execute([$previousList]);
$connection->prepare("UPDATE tier_lists SET visibility = 'public', share_token = REPEAT('b', 64),
    created_at = '2020-01-01', updated_at = '2020-01-02' WHERE id = ?")->execute([$previousBoard]);
$connection->prepare("INSERT INTO lists (user_id, title, visibility, share_token) VALUES
    (?, 'Unlisted migration fixture', 'unlisted', REPEAT('c', 64)), (?, 'Private migration fixture', 'private', NULL)")
    ->execute([$previousUser, $previousUser]);
$connection->exec("INSERT INTO users (email, password_hash) VALUES ('migration-private@example.test', 'fixture')");
$privateUser = $connection->lastInsertId();

$communityVersions = array_slice(array_keys($versions), 0, 10);
verify(migrateFixtureThrough($connection, $config['database'], $communityVersions) === array_fill_keys($profileVersions, 'already applied')
    + ['010_add_community_discovery' => 'applied'], 'Migration 010 must upgrade a 009 database.');
$baseline = $connection->query("SELECT profile_published_at FROM users WHERE username = 'migration_reader'")->fetchColumn();
verify(is_string($baseline) && $baseline > '2020-01-02'
    && $connection->query("SELECT public_profile_updated_at FROM users WHERE username = 'migration_reader'")->fetchColumn() === $baseline
    && $connection->query("SELECT profile_published_at FROM users WHERE email = 'migration-private@example.test'")->fetchColumn() === null,
    'Only Public profiles receive the migration-time publication baseline.');
foreach (['lists' => 'a', 'tier_lists' => 'b'] as $table => $letter) {
    $row = $connection->query("SELECT visibility, share_token, updated_at, published_at FROM $table WHERE visibility = 'public'")->fetch();
    verify($row === ['visibility' => 'public', 'share_token' => str_repeat($letter, 64),
        'updated_at' => '2020-01-02 00:00:00.000000', 'published_at' => $baseline],
        'Migration 010 must retain link tokens, visibility and update dates while sharing one baseline.');
}
verify((int) $connection->query("SELECT COUNT(*) FROM lists WHERE visibility <> 'public' AND published_at IS NOT NULL")->fetchColumn() === 0,
    'Migration 010 must leave Private and Unlisted lists unpublished.');
$coverVersions = [...$communityVersions, '011_add_tier_list_covers'];
verify(migrateFixtureThrough($connection, $config['database'], $coverVersions) === array_fill_keys($communityVersions, 'already applied')
    + ['011_add_tier_list_covers' => 'applied'], 'Migration 011 must upgrade a 010 database.');
$requirements = require dirname(__DIR__) . '/database/readiness.php';
$verifyReadiness = static fn () => SchemaReadiness::verify(
    $connection,
    $config['database'],
    dirname(__DIR__) . '/database/migrations',
    $requirements,
);
$expectUnready = static function (string $message) use ($verifyReadiness): void {
    try {
        $verifyReadiness();
    } catch (RuntimeException $error) {
        verify(str_contains($error->getMessage(), $message), 'Schema readiness returned the wrong diagnostic.');
        return;
    }
    throw new RuntimeException('An incompatible schema was accepted.');
};
$expectUnready('Pending migrations: 012_add_user_session_version');
$placement->execute([$previousBoard]);
verify((int) $placement->fetch()['revision'] === 2
    && (int) $connection->query('SELECT COUNT(*) FROM tier_list_covers')->fetchColumn() === 0,
    'Migration 011 must preserve existing saved boards and leave generation to owners.');
$sessionVersions = [...$coverVersions, '012_add_user_session_version'];
verify(migrateFixtureThrough($connection, $config['database'], $sessionVersions) === array_fill_keys($coverVersions, 'already applied')
    + ['012_add_user_session_version' => 'applied'], 'Migration 012 must upgrade an existing 011 database.');
verify((int) $connection->query('SELECT MIN(session_version) FROM users')->fetchColumn() === 1
    && (int) $connection->query('SELECT MAX(session_version) FROM users')->fetchColumn() === 1,
    'Migration 012 must initialize existing accounts to version 1.');
$expectUnready('Pending migrations: 013_add_tier_list_cover_quota');
$originalPng = coverPng();
$legacyCover = str_repeat('a', 32);
$connection->prepare("INSERT INTO tier_list_covers (list_id, cover_id, mode, revision, content_hash, sources, png)
    VALUES (?, ?, 'automatic', 2, UNHEX(SHA2('legacy', 256)), '', ?)")->execute([$previousBoard, $legacyCover, $originalPng]);
$quotaVersions = [...$sessionVersions, '013_add_tier_list_cover_quota'];
verify(migrateFixtureThrough($connection, $config['database'], $quotaVersions) === array_fill_keys($sessionVersions, 'already applied')
    + ['013_add_tier_list_cover_quota' => 'applied'], 'Migration 013 must upgrade a populated 012 database.');
$expectUnready('Pending migrations: 014_add_account_recovery');
$existingSessions = $connection->query('SELECT id, session_version FROM users ORDER BY id')->fetchAll();
$recoveryVersions = [...$quotaVersions, '014_add_account_recovery'];
verify(migrateFixtureThrough($connection, $config['database'], $recoveryVersions) === array_fill_keys($quotaVersions, 'already applied')
    + ['014_add_account_recovery' => 'applied'], 'Migration 014 must upgrade a populated 013 database.');
verify($connection->query('SELECT id, session_version FROM users ORDER BY id')->fetchAll() === $existingSessions
    && (int) $connection->query('SELECT COUNT(*) FROM users WHERE email_verified_at IS NOT NULL OR password_reset_at IS NOT NULL')->fetchColumn() === 0,
    'Migration 014 must leave existing addresses unverified, record no earlier resets, and preserve all session versions.');
$expectUnready('Pending migrations: 015_create_pending_signups');
$database = new Database();
$worker = new AccountMailWorker($database, new RateLimiter($database, require dirname(__DIR__) . '/config/rate_limits.php'),
    'https://signup.example.test', static function (): never { throw new RuntimeException('Unexpected fixture mail.'); });
verify($worker->drain() === ['sent' => 0, 'failed' => 0, 'skipped' => 0],
    'Recovery-only mail must work before migration 015 creates the signup table.');
$signupVersion = '015_create_pending_signups';
$candidateBackend = dirname(__DIR__);
define('MYFUNLIST_STAGING_MIGRATION_LIBRARY', true);
require dirname(__DIR__, 2) . '/scripts/deploy/staging-additive-migration.php';
verify(migrationStatus($connection, $config['database'], $candidateBackend, $signupVersion) === [true, true, false],
    'Rollout must recognize 015 as the sole pending migration.');
$connection->exec('CREATE TABLE pending_signups (unexpected INT) ENGINE=InnoDB');
try {
    verify(migrationStatus($connection, $config['database'], $candidateBackend, $signupVersion) === [true, true, true],
        'Rollout must detect partial 015 objects before DDL.');
} finally {
    $connection->exec('DROP TABLE pending_signups');
}
$existingAccounts = $connection->query('SELECT * FROM users ORDER BY id')->fetchAll();
verify($runner->migrate() === array_fill_keys($recoveryVersions, 'already applied')
    + [$signupVersion => 'applied'], 'Migration 015 must upgrade a populated 014 database.');
verify($connection->query('SELECT * FROM users ORDER BY id')->fetchAll() === $existingAccounts
    && (int) $connection->query('SELECT COUNT(*) FROM pending_signups')->fetchColumn() === 0,
    'Migration 015 must preserve existing users and start with an empty pending signup table.');
$connection->exec('ALTER TABLE pending_signups DROP INDEX uq_pending_signup_token,
    ADD INDEX uq_pending_signup_token (token_digest)');
try {
    $expectUnready('pending_signups.uq_pending_signup_token (unique index)');
} finally {
    $connection->exec('ALTER TABLE pending_signups DROP INDEX uq_pending_signup_token,
        ADD UNIQUE INDEX uq_pending_signup_token (token_digest)');
}
$legacyQuery = $connection->prepare('SELECT c.cover_id, c.png, c.png_bytes FROM tier_list_covers c
    JOIN tier_lists l ON l.id = c.list_id AND l.revision = c.revision WHERE l.id = ?');
$legacyQuery->execute([$previousBoard]);
verify($legacyQuery->fetch() === ['cover_id' => $legacyCover, 'png' => $originalPng, 'png_bytes' => strlen($originalPng)],
    'Cover data and the older read predicate must survive migration with exact generated bytes.');
$restoredPng = maximumSizeCoverPng();
$connection->prepare('UPDATE tier_list_covers SET png = ? WHERE list_id = ?')->execute([$restoredPng, $previousBoard]);
$legacyQuery->execute([$previousBoard]);
verify($legacyQuery->fetch() === ['cover_id' => $legacyCover, 'png' => $restoredPng, 'png_bytes' => strlen($restoredPng)],
    'Writing only base columns must derive the correct size for older writers and logical imports.');
$plan = $connection->query('EXPLAIN SELECT mode, SUM(png_bytes) FROM tier_list_covers
    FORCE INDEX (idx_tier_list_cover_mode_bytes) GROUP BY mode')->fetch();
verify($plan['key'] === 'idx_tier_list_cover_mode_bytes' && str_contains($plan['Extra'], 'Using index'),
    'Global admission must be covered by the byte-count index.');
$connection->exec('DELETE FROM tier_list_cover_quota WHERE id = 1');
try {
    $expectUnready('tier_list_cover_quota (singleton row)');
} finally {
    $connection->exec('INSERT INTO tier_list_cover_quota (id) VALUES (1)');
}
$verifyReadiness();
$replaceByteLength = static function (string $definition) use ($connection): void {
    $connection->exec('ALTER TABLE tier_list_covers DROP INDEX idx_tier_list_cover_mode_bytes, DROP COLUMN png_bytes');
    $connection->exec("ALTER TABLE tier_list_covers ADD COLUMN png_bytes $definition,
        ADD INDEX idx_tier_list_cover_mode_bytes (mode, png_bytes)");
};
$storedByteLength = 'INT UNSIGNED GENERATED ALWAYS AS (OCTET_LENGTH(png)) STORED';
foreach ([
    'INT UNSIGNED',
    'INT UNSIGNED GENERATED ALWAYS AS (OCTET_LENGTH(png)) VIRTUAL',
    'INT UNSIGNED GENERATED ALWAYS AS (OCTET_LENGTH(content_hash)) STORED',
    'INT UNSIGNED GENERATED ALWAYS AS (OCTET_LENGTH(png) + 1) STORED',
] as $wrongDefinition) {
    $replaceByteLength($wrongDefinition);
    try {
        $expectUnready('tier_list_covers.png_bytes (stored byte length)');
    } finally {
        $replaceByteLength($storedByteLength);
    }
}
$connection->exec('ALTER TABLE tier_list_covers DROP INDEX idx_tier_list_cover_mode_bytes,
    ADD INDEX idx_tier_list_cover_mode_bytes (png_bytes, mode)');
try {
    $expectUnready('tier_list_covers.idx_tier_list_cover_mode_bytes (covering index)');
} finally {
    $connection->exec('ALTER TABLE tier_list_covers DROP INDEX idx_tier_list_cover_mode_bytes,
        ADD INDEX idx_tier_list_cover_mode_bytes (mode, png_bytes)');
}
$verifyReadiness();
$connection->exec("INSERT INTO schema_migrations (version) VALUES ('999_fixture_unknown')");
try {
    $expectUnready('contains versions this release does not recognize');
} finally {
    $connection->exec("DELETE FROM schema_migrations WHERE version = '999_fixture_unknown'");
}
$connection->exec('ALTER TABLE users ALTER COLUMN session_version SET DEFAULT 2');
try {
    $expectUnready('users.session_version (definition)');
} finally {
    $connection->exec('ALTER TABLE users ALTER COLUMN session_version SET DEFAULT 1');
}
$verifyReadiness();
$connection->prepare('DELETE FROM users WHERE id = ?')->execute([$privateUser]);
$connection->prepare('DELETE FROM users WHERE id = ?')->execute([$previousUser]);
$connection->prepare('DELETE FROM media WHERE id = ?')->execute([$previousMedia]);

verify($runner->status() === array_fill_keys(array_keys($versions), 'applied'), 'Migration tracking must record all versions.');
verify($runner->migrate() === array_fill_keys(array_keys($versions), 'already applied'), 'Rerunning must not reapply DDL.');
verify((int) $connection->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === count($versions),
    'Migration tracking must contain only the expected versions.');

$displayColumn = $connection->query(<<<'SQL'
SELECT is_nullable, character_maximum_length FROM information_schema.columns
WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'display_name'
SQL)->fetch();
verify($displayColumn !== false && $displayColumn['is_nullable'] === 'YES'
    && (int) $displayColumn['character_maximum_length'] === 80,
    'Display name must be nullable and limited to 80 characters.');

$tables = $connection->query(<<<'SQL'
SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()
SQL)->fetchAll(PDO::FETCH_COLUMN);
sort($tables);
verify($tables === ['account_mail_queue', 'account_recovery_tokens', 'list_items', 'lists', 'media',
    'open_library_state', 'pending_signups', 'rate_limit_counters', 'schema_migrations',
    'tier_list_cover_quota', 'tier_list_covers', 'tier_list_items', 'tier_list_tiers', 'tier_lists', 'user_media', 'users'],
    'The migration must create only the expected tables.');

$indexes = $connection->query(<<<'SQL'
SELECT index_name FROM information_schema.statistics WHERE table_schema = DATABASE()
SQL)->fetchAll(PDO::FETCH_COLUMN);
foreach (['uq_users_email', 'uq_media_external_identity', 'uq_user_media_user_media',
    'idx_user_media_user_added', 'idx_user_media_media', 'PRIMARY',
    'idx_lists_user_updated', 'idx_list_items_user_media', 'idx_rate_limit_expires',
    'idx_users_community', 'idx_lists_community', 'idx_tier_lists_community'] as $index) {
    verify(in_array($index, $indexes, true), "Missing index {$index}.");
}

$deleteRules = $connection->query(<<<'SQL'
SELECT constraint_name, delete_rule FROM information_schema.referential_constraints
WHERE constraint_schema = DATABASE() AND table_name = 'user_media'
SQL)->fetchAll(PDO::FETCH_KEY_PAIR);
verify(($deleteRules['fk_user_media_user'] ?? null) === 'CASCADE', 'User deletion must cascade.');
verify(($deleteRules['fk_user_media_media'] ?? null) === 'RESTRICT', 'Referenced media deletion must be restricted.');
$listRules = $connection->query(<<<'SQL'
SELECT constraint_name, delete_rule FROM information_schema.referential_constraints
WHERE constraint_schema = DATABASE() AND table_name IN ('lists', 'list_items')
SQL)->fetchAll(PDO::FETCH_KEY_PAIR);
foreach (['fk_lists_user', 'fk_list_items_list', 'fk_list_items_user_media'] as $constraint) {
    verify(($listRules[$constraint] ?? null) === 'CASCADE', "Missing list cascade: {$constraint}.");
}

verify(MediaRules::supports('google-books', 'book'), 'Google Books books must be supported.');
verify(MediaRules::supports('tmdb', 'movie') && MediaRules::supports('tmdb', 'tv'),
    'TMDB movies and TV must be supported.');
verify(MediaRules::supports('rawg', 'game'), 'RAWG games must be supported.');
verify(!MediaRules::supports('tmdb', 'book') && !MediaRules::supports('rawg', 'tv'),
    'Invalid source/media combinations must fail.');

$defaults = [
    'book' => 'want-to-read',
    'movie' => 'want-to-watch',
    'tv' => 'want-to-watch',
    'game' => 'want-to-play',
];
foreach ($defaults as $type => $status) {
    verify(MediaRules::defaultStatus($type) === $status, "Wrong default for {$type}.");
    verify(MediaRules::isValidStatus($type, $status), "Invalid default for {$type}.");
}
verify(MediaRules::isValidStatus('book', 'finished'), 'Book completion must be valid.');
verify(MediaRules::isValidStatus('movie', 'watched'), 'Watched movies must be valid.');
verify(MediaRules::isValidStatus('tv', 'completed'), 'Completed TV must be valid.');
verify(MediaRules::isValidStatus('game', 'dropped'), 'Dropped games must be valid.');
verify(!MediaRules::isValidStatus('movie', 'reading') && !MediaRules::isValidStatus('book', 'watched'),
    'Cross-media statuses must fail.');
verify(MediaRules::isValidRating(null) && MediaRules::isValidRating(0.5)
    && MediaRules::isValidRating(8.5) && MediaRules::isValidRating(10),
    'Valid ratings must pass.');
verify(!MediaRules::isValidRating(0) && !MediaRules::isValidRating(10.5)
    && !MediaRules::isValidRating(8.1) && !MediaRules::isValidRating('8.5'),
    'Invalid range, increment, and type must fail.');

$connection->beginTransaction();
try {
    $insertUser = $connection->prepare('INSERT INTO users (email, password_hash) VALUES (?, ?)');
    $hash = password_hash('fixture-password', PASSWORD_DEFAULT);
    $insertUser->execute(['person@example.test', $hash]);
    $userOne = $connection->lastInsertId();
    verify($connection->query('SELECT display_name FROM users WHERE id = ' . (int) $userOne)->fetchColumn() === null,
        'Existing-style users must have a null display name.');
    $insertUser->execute(['other@example.test', $hash]);
    $userTwo = $connection->lastInsertId();
    expectConstraint(static fn () => $insertUser->execute(['PERSON@example.test', $hash]),
        'Email uniqueness must be case-insensitive.');

    $media = new MediaRepository($connection);
    $movie = $media->create('tmdb', 'movie', '123', 'Example Movie', [
        'releaseDate' => '2026-01-02',
        'posterImage' => null,
        'description' => 'Café',
    ]);
    $show = $media->create('tmdb', 'tv', '123', 'Example Show', ['firstAirYear' => '2026']);
    verify($movie !== $show, 'TMDB movie and TV identities must be distinct.');
    $book = $media->create('google-books', 'book', 'book-1', 'Example Book', ['authors' => ['A. Author']]);
    $game = $media->create('rawg', 'game', 'game-1', 'Example Game', ['platforms' => ['PC']]);
    verify($book !== $game && $media->findById($game)['metadata']['platforms'] === ['PC'],
        'Book and game metadata must fit the shared table.');
    expectConstraint(static fn () => $media->create('tmdb', 'movie', '123', 'Duplicate', []),
        'External media identity must be unique.');
    verify($media->findById($movie)['metadata']['description'] === 'Café',
        'Normalized UTF-8 metadata must round-trip.');
    verify(is_string($media->findById($movie)['id']), 'Internal IDs must be represented as strings.');

    $insertLink = $connection->prepare(
        'INSERT INTO user_media (user_id, media_id, status, rating) VALUES (?, ?, ?, ?)',
    );
    $insertLink->execute([$userOne, $movie, 'want-to-watch', null]);
    $insertLink->execute([$userTwo, $movie, 'watched', 8.5]);
    verify((int) $connection->query('SELECT COUNT(*) FROM user_media')->fetchColumn() === 2,
        'Two users may share one media row.');
    expectConstraint(static fn () => $insertLink->execute([$userOne, $movie, 'watched', null]),
        'A user must not add the same media twice.');
    expectConstraint(static fn () => $insertLink->execute([$userOne, $show, 'watching', 10.5]),
        'Database must reject ratings above 10.');
    expectConstraint(static fn () => $insertLink->execute([$userOne, $show, 'watching', 0.0]),
        'Database must reject ratings below 0.5.');
    expectConstraint(static fn () => $insertLink->execute(['999999999999', $show, 'watching', null]),
        'Foreign keys must reject absent users.');
    expectConstraint(static fn () => $connection->prepare(
        'INSERT INTO media (source, media_type, source_id, title, metadata) VALUES (?, ?, ?, ?, ?)',
    )->execute(['rawg', 'game', 'bad-json', 'Broken', '{bad']),
        'Database must reject invalid JSON metadata.');

    $timestamps = $connection->query('SELECT added_at, updated_at FROM user_media LIMIT 1')->fetch();
    verify($timestamps['added_at'] !== null && $timestamps['updated_at'] !== null,
        'Database must populate UTC-oriented timestamps.');

    $insertList = $connection->prepare('INSERT INTO lists (user_id, title, description) VALUES (?, ?, ?)');
    $insertList->execute([$userOne, 'Favorites', null]);
    $listOne = $connection->lastInsertId();
    $insertList->execute([$userOne, 'Favorites', 'Another list with the same title']);
    $listTwo = $connection->lastInsertId();
    $insertList->execute([$userTwo, 'Favorites', null]);
    $otherList = $connection->lastInsertId();
    verify($connection->query('SELECT description FROM lists WHERE id = ' . (int) $listOne)->fetchColumn() === null,
        'List description must be nullable and titles need not be unique.');
    $entryIds = $connection->query('SELECT user_id, id FROM user_media')->fetchAll(PDO::FETCH_KEY_PAIR);
    $insertListItem = $connection->prepare('INSERT INTO list_items (list_id, user_media_id) VALUES (?, ?)');
    $insertListItem->execute([$listOne, $entryIds[$userOne]]);
    $insertListItem->execute([$listTwo, $entryIds[$userOne]]);
    $insertListItem->execute([$otherList, $entryIds[$userTwo]]);
    expectConstraint(static fn () => $insertListItem->execute([$listOne, $entryIds[$userOne]]),
        'List membership must be unique.');
    $connection->prepare('DELETE FROM lists WHERE id = ?')->execute([$listTwo]);
    verify((int) $connection->query('SELECT COUNT(*) FROM list_items')->fetchColumn() === 2,
        'Deleting one list must remove only its memberships.');

    expectConstraint(static fn () => $connection->prepare('DELETE FROM media WHERE id = ?')->execute([$movie]),
        'Referenced media deletion must be restricted.');
    $connection->prepare('DELETE FROM users WHERE id = ?')->execute([$userTwo]);
    verify((int) $connection->query('SELECT COUNT(*) FROM user_media')->fetchColumn() === 1,
        'Deleting one user must remove only their relationship.');
    verify((int) $connection->query('SELECT COUNT(*) FROM lists')->fetchColumn() === 1
        && (int) $connection->query('SELECT COUNT(*) FROM list_items')->fetchColumn() === 1,
        'Deleting a user must cascade their lists and memberships.');
    verify($media->findById($movie) !== null, 'Deleting a user must retain shared media.');
    $connection->prepare('DELETE FROM user_media WHERE id = ?')->execute([$entryIds[$userOne]]);
    verify((int) $connection->query('SELECT COUNT(*) FROM list_items')->fetchColumn() === 0
        && (int) $connection->query('SELECT COUNT(*) FROM lists')->fetchColumn() === 1,
        'Removing Library media must remove membership but retain the Custom List.');
} finally {
    if ($connection->inTransaction()) {
        $connection->rollBack();
    }
}

echo "Core schema and domain checks passed.\n";
