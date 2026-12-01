<?php

declare(strict_types=1);

use MyFunList\Config;
use MyFunList\Infrastructure\Database;
use MyFunList\Infrastructure\Migrations\MigrationRunner;

const VERSION = '010_add_community_discovery';
const TARGET_SQL = 'SELECT SHA2(CONCAT_WS(CHAR(31), DATABASE(), @@hostname, @@port, @@socket), 256)';
const TABLES = ['schema_migrations', 'users', 'media', 'user_media', 'lists', 'list_items', 'rate_limit_counters',
    'open_library_state', 'tier_lists', 'tier_list_tiers', 'tier_list_items'];
const ADDED_COLUMNS = [
    'users.profile_published_at', 'users.public_profile_updated_at', 'lists.published_at', 'tier_lists.published_at',
];
const EXPECTED_INDEXES = [
    'idx_lists_community' => ['lists', 'visibility', 'published_at', 'id'],
    'idx_tier_lists_community' => ['tier_lists', 'visibility', 'published_at', 'id'],
    'idx_users_community' => ['users', 'profile_visibility', 'profile_published_at', 'id'],
];

function check(bool $valid): void
{
    if (!$valid) throw new RuntimeException('Release verification failed.');
}

function writePrivate(string $path, string $value): void
{
    check(file_put_contents($path, $value, LOCK_EX) === strlen($value) && chmod($path, 0600));
}

function snapshot(PDO $db): array
{
    $orders = ['users' => 'id', 'media' => 'id', 'user_media' => 'id', 'lists' => 'id',
        'list_items' => 'list_id, user_media_id', 'tier_lists' => 'id',
        'tier_list_tiers' => 'list_id, tier_key', 'tier_list_items' => 'list_id, tier_key, position'];
    $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
    $db->beginTransaction();
    $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    try {
        $result = [];
        foreach ($orders as $table => $order) {
            $hash = hash_init('sha256');
            $count = 0;
            $rows = $db->query("SELECT * FROM $table ORDER BY $order");
            foreach ($rows as $row) {
                unset($row['published_at'], $row['profile_published_at'], $row['public_profile_updated_at']);
                hash_update($hash, json_encode($row, JSON_THROW_ON_ERROR) . "\n");
                $count++;
            }
            $rows->closeCursor();
            $result[$table] = [$count, hash_final($hash)];
        }
        $db->commit();
        return $result;
    } finally {
        if ($db->inTransaction()) $db->rollBack();
        $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
    }
}

function columns(PDO $db): array
{
    return $db->query("SELECT CONCAT(table_name, '.', column_name) AS col, data_type, is_nullable, datetime_precision, column_default
        FROM information_schema.columns WHERE table_schema = DATABASE()
        AND ((table_name = 'users' AND column_name IN ('profile_published_at', 'public_profile_updated_at'))
          OR (table_name IN ('lists', 'tier_lists') AND column_name = 'published_at')) ORDER BY col")
        ->fetchAll();
}

function indexes(PDO $db): array
{
    $result = [];
    foreach ($db->query("SELECT index_name, table_name, column_name, non_unique FROM information_schema.statistics
        WHERE table_schema = DATABASE() AND index_name IN ('idx_lists_community', 'idx_tier_lists_community', 'idx_users_community')
        ORDER BY index_name, seq_in_index") as $row) {
        check((int) $row['non_unique'] === 1);
        $result[$row['index_name']] ??= [$row['table_name']];
        $result[$row['index_name']][] = $row['column_name'];
    }
    return $result;
}

function verifyColumns(PDO $db): void
{
    $found = columns($db);
    $expected = ADDED_COLUMNS;
    sort($expected);
    check(array_column($found, 'col') === $expected && indexes($db) === EXPECTED_INDEXES);
    foreach ($found as $column) {
        check($column['data_type'] === 'datetime' && (int) $column['datetime_precision'] === 6 && $column['is_nullable'] === 'YES'
            && in_array($column['column_default'], [null, 'NULL'], true));
    }
}

function verifyBaseline(PDO $db, string $earliest, string $latest): void
{
    check((int) $db->query("SELECT COUNT(*) FROM users
        WHERE (profile_visibility = 'public' AND (profile_published_at IS NULL
            OR NOT (profile_published_at <=> public_profile_updated_at)))
           OR (profile_visibility <> 'public' AND (profile_published_at IS NOT NULL OR public_profile_updated_at IS NOT NULL))")
        ->fetchColumn() === 0);
    foreach (['lists', 'tier_lists'] as $table) {
        check((int) $db->query("SELECT COUNT(*) FROM $table WHERE (visibility = 'public') <> (published_at IS NOT NULL)")
            ->fetchColumn() === 0);
    }
    $dates = $db->query("SELECT profile_published_at AS publication FROM users WHERE profile_published_at IS NOT NULL
        UNION SELECT published_at FROM lists WHERE published_at IS NOT NULL
        UNION SELECT published_at FROM tier_lists WHERE published_at IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    check(count($dates) <= 1 && ($dates === [] || ($dates[0] >= $earliest && $dates[0] <= $latest)));
    echo $dates === []
        ? "Publication rules verified. No existing Public rows needed the baseline.\n"
        : "Existing Public rows share one UTC migration-time baseline. Private and Unlisted rows have no publication dates.\n";
}

function verifyBackup(string $backup, string $target): void
{
    $manifest = file_get_contents("$backup/database.sql.gz.sha256");
    check(hash_equals($target, trim(file_get_contents("$backup/database.identity") ?: ''))
        && preg_match('/^([a-f0-9]{64})  database\.sql\.gz\n$/D', $manifest ?: '', $digest) === 1
        && hash_equals($digest[1], hash_file('sha256', "$backup/database.sql.gz") ?: ''));
}

$phase = $argv[1] ?? '';
$step = 'staging identity and migration ledger';
$started = false;
try {
    require getcwd() . '/config/environment.php';
    check(in_array($phase, ['prepare', 'apply', 'finish'], true));
    $env = $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV');
    $tierGate = $_ENV['TIER_LISTS_ENABLED'] ?? $_SERVER['TIER_LISTS_ENABLED'] ?? getenv('TIER_LISTS_ENABLED');
    $config = Config::database();
    check($env === 'production' && $tierGate === 'true'
        && preg_match('/^[a-zA-Z0-9_]+$/D', $config['database']) === 1
        && !in_array(strtolower($config['database']), ['myfunlist_test', 'mysql', 'sys', 'information_schema', 'performance_schema'], true));
    $db = (new Database())->connect();
    check($db->query('SELECT DATABASE()')->fetchColumn() === $config['database']
        && $db->query('SELECT @@session.time_zone')->fetchColumn() === '+00:00');
    $target = $db->query(TARGET_SQL)->fetchColumn();
    check(is_string($target) && preg_match('/^[a-f0-9]{64}$/D', $target) === 1);
    $scratch = getenv('RELEASE_SCRATCH');
    $state = getenv('RELEASE_STATE');
    $migrationDir = $phase === 'finish' ? getcwd() . '/database/migrations' : "$scratch/migrations";
    $runner = new MigrationRunner($db, $migrationDir, $config['database']);
    $status = $runner->status();
    $ledger = $db->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
    check(count($status) === 10 && array_keys($status)[8] === '009_add_public_profiles'
        && ($status[VERSION] ?? null) === ($phase === 'finish' ? 'applied' : 'pending')
        && $ledger === array_keys(array_filter($status, static fn (string $value): bool => $value === 'applied'))
        && count($ledger) === ($phase === 'finish' ? 10 : 9));

    if ($phase === 'finish') {
        $step = 'pre-unlock migration and unchanged application data';
        $record = json_decode(file_get_contents("$state/verified"), true, flags: JSON_THROW_ON_ERROR);
        check(hash_equals($target, $record['target']));
        verifyBackup($record['backup'], $target);
        verifyColumns($db);
        verifyBaseline($db, $record['earliest'], $record['latest']);
        check(snapshot($db) === $record['data']);
        echo "Deployed checkout, migration, backup integrity and original application data verified before restoring writes.\n";
        exit(0);
    }

    check(columns($db) === [] && indexes($db) === []);
    $engines = $db->query("SELECT table_name, engine FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name")->fetchAll(PDO::FETCH_KEY_PAIR);
    check(array_diff(TABLES, array_keys($engines)) === [] && array_diff($engines, ['InnoDB']) === []);
    if ($phase === 'prepare') {
        $step = 'private native client configuration';
        $quote = static fn ($value) => '"' . str_replace(["\\", "\"", "\n", "\r", "\t"], ["\\\\", "\\\"", "\\n", "\\r", "\\t"], (string) $value) . '"';
        writePrivate("$scratch/client.cnf", "[client]\nhost=" . $quote($config['host']) . "\nport=" . $quote($config['port'])
            . "\nuser=" . $quote($config['username']) . "\npassword=" . $quote($config['password']) . "\n");
        writePrivate("$scratch/database", $config['database'] . "\n");
        writePrivate("$scratch/target", "$target\n");
        writePrivate("$scratch/target-query", TARGET_SQL . ";\n");
        writePrivate("$scratch/tables", implode("\n", array_keys($engines)) . "\n");
        echo "Staging database identity verified. Migration 010 is pending without partial DDL.\n";
        exit(0);
    }

    $step = 'backup identity and pre-migration application snapshot';
    $backup = getenv('RELEASE_BACKUP');
    verifyBackup($backup, $target);
    $data = snapshot($db);
    $db->exec('SET SESSION lock_wait_timeout = 20');
    $earliest = $db->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
    writePrivate("$state/ddl-started", "$earliest\n");
    $started = true;
    $step = 'migration 010 DDL and data statements';
    $result = $runner->migrate();
    $latest = $db->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
    $step = 'post-migration ledger, columns, indexes and publication rules';
    check(($result[VERSION] ?? null) === 'applied'
        && $db->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN) === [...$ledger, VERSION]
        && ($runner->status()[VERSION] ?? null) === 'applied');
    verifyColumns($db);
    verifyBaseline($db, $earliest, $latest);
    $step = 'post-migration existing data preservation';
    check(snapshot($db) === $data);
    writePrivate("$state/verified", json_encode(compact('target', 'backup', 'data', 'earliest', 'latest'), JSON_THROW_ON_ERROR));
    echo "Migration 010 applied and verified. Existing account, Library, list, visibility and sharing data matched private pre-migration digests.\n";
} catch (Throwable) {
    fwrite(STDERR, "Staging verification failed during $step. Inspect actual state before any retry or deployment.\n");
    if (isset($db, $runner)) {
        try {
            $recorded = ($runner->status()[VERSION] ?? '') === 'applied' ? 'recorded' : 'not recorded';
            fwrite(STDERR, "Read-only inspection: migration $recorded, " . count(columns($db))
                . " publication columns and " . count(indexes($db)) . " Community indexes.\n");
        } catch (Throwable) {
            fwrite(STDERR, "Read-only inspection could not finish. Inspect the private host.\n");
        }
    }
    if ($started) fwrite(STDERR, "Temporary write protection must stay in place until the migration state is resolved.\n");
    exit(1);
}
