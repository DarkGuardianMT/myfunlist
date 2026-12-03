<?php

declare(strict_types=1);

use MyFunList\Config;
use MyFunList\Infrastructure\Database;
use MyFunList\Infrastructure\Migrations\MigrationRunner;

const VERSION = '011_add_tier_list_covers';
const TARGET_SQL = 'SELECT SHA2(CONCAT_WS(CHAR(31), DATABASE(), @@hostname, @@port, @@socket), 256)';
const TABLES = ['list_items', 'lists', 'media', 'open_library_state', 'rate_limit_counters', 'schema_migrations',
    'tier_list_items', 'tier_list_tiers', 'tier_lists', 'user_media', 'users'];

function check(bool $valid): void
{
    if (!$valid) throw new RuntimeException('Staging migration check failed.');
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

function verifyTable(PDO $db): void
{
    $columns = $db->query("SELECT column_name, data_type, column_type, character_maximum_length, collation_name, is_nullable
        FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'tier_list_covers'
        ORDER BY ordinal_position")->fetchAll(PDO::FETCH_UNIQUE);
    check(array_keys($columns) === ['list_id', 'cover_id', 'mode', 'revision', 'content_hash', 'sources', 'png']
        && array_unique(array_column($columns, 'is_nullable')) === ['NO']
        && array_column($columns, 'data_type') === ['bigint', 'char', 'enum', 'int', 'binary', 'set', 'mediumblob']
        && str_ends_with($columns['list_id']['column_type'], ' unsigned') && str_ends_with($columns['revision']['column_type'], ' unsigned')
        && (int) $columns['cover_id']['character_maximum_length'] === 32 && $columns['cover_id']['collation_name'] === 'ascii_bin'
        && $columns['mode']['column_type'] === "enum('automatic','custom')"
        && $columns['sources']['column_type'] === "set('tmdb','rawg')" && $columns['sources']['collation_name'] === 'ascii_bin'
        && (int) $columns['content_hash']['character_maximum_length'] === 32);
    $indexes = $db->query("SELECT index_name, column_name, non_unique FROM information_schema.statistics
        WHERE table_schema = DATABASE() AND table_name = 'tier_list_covers' ORDER BY index_name")->fetchAll(PDO::FETCH_UNIQUE);
    check(count($indexes) === 2 && $indexes['PRIMARY']['column_name'] === 'list_id'
        && $indexes['cover_id']['column_name'] === 'cover_id'
        && array_map('intval', array_column($indexes, 'non_unique')) === [0, 0]);
    $cascade = $db->query("SELECT k.column_name, k.referenced_table_name, k.referenced_column_name, r.delete_rule
        FROM information_schema.key_column_usage k JOIN information_schema.referential_constraints r
            ON r.constraint_schema = k.constraint_schema AND r.constraint_name = k.constraint_name AND r.table_name = k.table_name
        WHERE k.table_schema = DATABASE() AND k.table_name = 'tier_list_covers'")->fetchAll(PDO::FETCH_NUM);
    check($cascade === [['list_id', 'tier_lists', 'id', 'CASCADE']]);
    $checks = $db->query("SELECT constraint_name, check_clause FROM information_schema.check_constraints
        WHERE constraint_schema = DATABASE() AND table_name = 'tier_list_covers' ORDER BY constraint_name")->fetchAll(PDO::FETCH_KEY_PAIR);
    $normalized = array_map(static fn (string $sql): string => strtolower(str_replace(["`", ' '], '', $sql)), $checks);
    check($normalized === ['chk_tier_list_covers_revision' => 'revision>0',
        'chk_tier_list_covers_size' => 'octet_length(png)between1and1048576']
        && (int) $db->query('SELECT COUNT(*) FROM tier_list_covers')->fetchColumn() === 0);
    echo "Verified empty InnoDB cover table, columns, primary and unique indexes, revision and byte-size checks, and board deletion cascade.\n";
}

$step = 'staging identity and migration ledger';
try {
    require getcwd() . '/config/environment.php';
    $phase = $argv[1] ?? '';
    $config = Config::database();
    $env = $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV');
    $tierGate = $_ENV['TIER_LISTS_ENABLED'] ?? $_SERVER['TIER_LISTS_ENABLED'] ?? getenv('TIER_LISTS_ENABLED');
    check(in_array($phase, ['prepare', 'apply'], true) && $env === 'production' && $tierGate === 'true'
        && preg_match('/^[a-zA-Z0-9_]+$/D', $config['database']) === 1
        && !in_array(strtolower($config['database']), ['myfunlist_test', 'mysql', 'sys', 'information_schema', 'performance_schema'], true));
    $db = (new Database())->connect();
    check($db->query('SELECT DATABASE()')->fetchColumn() === $config['database']
        && $db->query('SELECT @@session.time_zone')->fetchColumn() === '+00:00'
        && !$db->getAttribute(PDO::ATTR_EMULATE_PREPARES));
    $target = $db->query(TARGET_SQL)->fetchColumn();
    check(is_string($target) && preg_match('/^[a-f0-9]{64}$/D', $target) === 1);
    $scratch = getenv('RELEASE_SCRATCH');
    $runner = new MigrationRunner($db, "$scratch/migrations", $config['database']);
    $status = $runner->status();
    $ledger = $db->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
    check(count($status) === 11 && count($ledger) === 10 && array_keys($status)[9] === '010_add_community_discovery'
        && ($status[VERSION] ?? null) === 'pending'
        && $ledger === array_keys(array_filter($status, static fn (string $value): bool => $value === 'applied')));
    $tableQuery = 'SELECT table_name, engine FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_type = \'BASE TABLE\' ORDER BY BINARY table_name';
    $engines = $db->query($tableQuery)->fetchAll(PDO::FETCH_KEY_PAIR);
    check(array_keys($engines) === TABLES && array_diff($engines, ['InnoDB']) === []);

    $step = 'zlib, database packet size and storage preflight';
    check(extension_loaded('zlib') && gzuncompress(gzcompress('tier-cover')) === 'tier-cover'
        && (int) $db->query('SELECT @@session.max_allowed_packet')->fetchColumn() >= 2 * 1048576);
    $allocated = (int) $db->query('SELECT COALESCE(SUM(data_length + index_length), 0)
        FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
    echo "Ledger 001–010 applied with 011 pending and absent. PHP CLI zlib and database packet headroom verified.\n";

    if ($phase === 'prepare') {
        $step = 'private native client configuration';
        $quote = static fn ($value) => '"' . addcslashes((string) $value, "\\\"\n\r\t") . '"';
        writePrivate("$scratch/client.cnf", "[client]\nhost=" . $quote($config['host']) . "\nport=" . $quote($config['port'])
            . "\nuser=" . $quote($config['username']) . "\npassword=" . $quote($config['password']) . "\n");
        writePrivate("$scratch/database", $config['database'] . "\n");
        writePrivate("$scratch/target", "$target\n");
        writePrivate("$scratch/target-query", TARGET_SQL . ";\n");
        writePrivate("$scratch/tables", implode("\n", TABLES) . "\n");
        writePrivate("$scratch/storage-kib", (string) max(524288, (int) ceil(2 * $allocated / 1024)));
        exit(0);
    }

    $step = 'backup integrity and exact pre-DDL row snapshot';
    $backup = getenv('RELEASE_BACKUP');
    $manifest = file_get_contents("$backup/database.sql.gz.sha256");
    check(hash_equals($target, trim(file_get_contents("$backup/database.identity") ?: ''))
        && preg_match('/^([a-f0-9]{64})  database\.sql\.gz\n$/D', $manifest ?: '', $digest) === 1
        && hash_equals($digest[1], hash_file('sha256', "$backup/database.sql.gz") ?: ''));
    $before = snapshot($db);
    $db->exec('SET SESSION lock_wait_timeout = 20');
    writePrivate(getenv('RELEASE_STATE') . '/ddl-started', gmdate(DATE_ATOM));
    $step = 'applying the single reviewed migration 011';
    check(($runner->migrate()[VERSION] ?? null) === 'applied');

    $step = 'post-migration ledger and table definition';
    check(($runner->status()[VERSION] ?? null) === 'applied'
        && $db->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN) === [...$ledger, VERSION]
        && $db->query($tableQuery)->fetchAll(PDO::FETCH_KEY_PAIR)['tier_list_covers'] === 'InnoDB');
    verifyTable($db);
    $step = 'post-migration original row counts, sharing tokens and publication timestamps';
    check(snapshot($db) === $before);
    echo "Migration 011 verified. Existing accounts, Library, lists, Tier Lists, placements, sharing tokens and publication data matched their pre-DDL counts and digests.\n";
} catch (Throwable) {
    fwrite(STDERR, "Staging verification failed during $step. Inspect actual state before any retry or deployment.\n");
    exit(1);
}
