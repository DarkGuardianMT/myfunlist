<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use MyFunList\Config;
use MyFunList\Infrastructure\Database;
use MyFunList\Infrastructure\Migrations\MigrationRunner;
use MyFunList\Infrastructure\Migrations\SchemaReadiness;

const MIGRATION_014 = '014_add_account_recovery';
const RECOVERY_TABLES = ['account_recovery_tokens', 'account_mail_queue'];
const RECOVERY_COLUMNS = ['email_verified_at', 'password_reset_at'];

function requireCheck(bool $valid): void
{
    if (!$valid) {
        throw new RuntimeException();
    }
}

function privateWrite(string $path, string $value): void
{
    requireCheck(file_put_contents($path, $value, LOCK_EX) === strlen($value) && chmod($path, 0600));
}

function identifier(string $value): string
{
    requireCheck(preg_match('/^[a-zA-Z0-9_]+$/D', $value) === 1);
    return "`$value`";
}

function verifyTarget(PDO $db, string $pin): void
{
    requireCheck(hash_equals($pin, (string) $db->query(SchemaReadiness::TARGET_IDENTITY_QUERY)->fetchColumn()));
}

function verifyOriginalSchema(PDO $db, string $database, string $live): void
{
    SchemaReadiness::verify($db, $database, "$live/database/migrations", require "$live/database/readiness.php");
}

function layout(PDO $db): array
{
    $tables = $db->query('SELECT table_name, engine FROM information_schema.tables
        WHERE table_schema = DATABASE() ORDER BY BINARY table_name')->fetchAll(PDO::FETCH_KEY_PAIR);
    requireCheck($tables !== [] && array_diff($tables, ['InnoDB']) === []);
    $layout = [];
    foreach (array_keys($tables) as $table) {
        $name = identifier($table);
        $columns = $db->query("SHOW FULL COLUMNS FROM $name")->fetchAll(PDO::FETCH_UNIQUE);
        foreach ($columns as &$column) {
            unset($column['Privileges']);
        }
        unset($column);
        $primary = $db->query("SHOW INDEX FROM $name WHERE Key_name = 'PRIMARY'")->fetchAll();
        $order = array_column($primary, 'Column_name', 'Seq_in_index');
        ksort($order, SORT_NUMERIC);
        requireCheck($columns !== [] && $order !== []);
        $layout[$table] = ['columns' => $columns, 'primary' => array_values($order)];
    }
    return $layout;
}

function snapshot(PDO $db, array $layout, bool $afterMigration = false): array
{
    $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
    $db->beginTransaction();
    $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    try {
        $snapshot = [];
        foreach ($layout as $table => $definition) {
            $columns = implode(', ', array_map('identifier', array_keys($definition['columns'])));
            $order = implode(', ', array_map('identifier', $definition['primary']));
            $filter = $afterMigration && $table === 'schema_migrations' ? "WHERE version <> '" . MIGRATION_014 . "'" : '';
            $rows = $db->query("SELECT $columns FROM " . identifier($table) . " $filter ORDER BY $order");
            $hash = hash_init('sha256');
            $count = 0;
            while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
                hash_update($hash, serialize($row));
                $count++;
            }
            $rows->closeCursor();
            $snapshot[$table] = [$count, hash_final($hash)];
        }
        return $snapshot;
    } finally {
        $db->rollBack();
        $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
    }
}

function migrationConnection(string $pinPath): PDO
{
    // Een al ingerichte, tijdelijke DDL-login mag alleen de gebruiker en het wachtwoord vervangen.
    $credentialsFile = dirname($pinPath) . '/myfunlist-staging-014-ddl.env';
    if (!file_exists($credentialsFile) && !is_link($credentialsFile)) {
        return (new Database())->connect(5);
    }
    requireCheck(is_file($credentialsFile) && !is_link($credentialsFile)
        && (fileperms($credentialsFile) & 0777) === 0600
        && fileowner($credentialsFile) === fileowner($pinPath));
    $credentials = Dotenv::parse(file_get_contents($credentialsFile));
    requireCheck(count($credentials) === 2 && isset($credentials['DB_USERNAME'], $credentials['DB_PASSWORD']));
    $environment = $_ENV;
    try {
        $_ENV = $credentials + $_ENV;
        return (new Database())->connect(5);
    } finally {
        $_ENV = $environment;
    }
}

if (PHP_SAPI !== 'cli' || $argc < 7) {
    exit(2);
}
[, $phase, $candidate, $live, $pinPath, $private, $backup] = $argv;
$stage = 'private staging configuration and database pin';
try {
    if ($phase === 'restore') {
        $stage = 'isolated restore verification';
        requireCheck(getenv('APP_ENV') === 'testing' && getenv('DB_DATABASE') === 'myfunlist_test'
            && getenv('DB_HOST') === 'localhost');
        require "$candidate/vendor/autoload.php";
        $restore = $argv[7];
        $db = new PDO("mysql:unix_socket=$restore/server.sock;dbname=myfunlist_test;charset=utf8mb4", 'root', '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $server = $db->query('SELECT @@datadir, @@socket, @@skip_networking')->fetch(PDO::FETCH_NUM);
        requireCheck(array_map('strval', $server) === ["$restore/data/", "$restore/server.sock", '1']);
        $db->exec("SET SESSION time_zone = '+00:00', collation_connection = 'utf8mb4_unicode_ci'");
        verifyOriginalSchema($db, 'myfunlist_test', $live);
        $schema = layout($db);
        requireCheck($schema === json_decode(file_get_contents("$private/schema.json"), true, flags: JSON_THROW_ON_ERROR));
        privateWrite("$backup/restore.json", json_encode([
            'layout' => $schema,
            'rows' => snapshot($db, $schema),
            'archive' => hash_file('sha256', "$backup/database.sql.gz"),
        ], JSON_THROW_ON_ERROR));
        exit;
    }

    requireCheck(is_file("$live/.env") && !is_link("$live/.env")
        && is_file($pinPath) && !is_link($pinPath) && (fileperms($pinPath) & 0777) === 0600);
    $pin = trim(file_get_contents($pinPath));
    requireCheck(preg_match('/^[a-f0-9]{64}$/D', $pin) === 1);
    $environmentDirectory = $live;
    require "$candidate/config/environment.php";
    $value = static fn (string $key): mixed => $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
    requireCheck($value('APP_ENV') === 'production' && in_array($value('ACCOUNT_RECOVERY_ENABLED'), [false, '', 'false'], true));
    $config = Config::database();
    $name = $config['database'];
    identifier($name);
    requireCheck(!in_array(strtolower($name), ['myfunlist_test', 'mysql', 'sys', 'information_schema', 'performance_schema'], true));

    $db = (new Database())->connect(5);
    verifyTarget($db, $pin);
    verifyOriginalSchema($db, $name, $live);

    if ($phase === 'backup') {
        $stage = 'native backup preparation';
        $existing = layout($db);
        $quote = static fn (string|int $value): string => '"' . addcslashes((string) $value, "\\\"\n\r\t") . '"';
        privateWrite("$private/client.cnf", "[client]\nhost=" . $quote($config['host']) . "\nport=" . $quote($config['port'])
            . "\nuser=" . $quote($config['username']) . "\npassword=" . $quote($config['password']) . "\n");
        privateWrite("$private/database", "$name\n");
        privateWrite("$private/identity.sql", SchemaReadiness::TARGET_IDENTITY_QUERY . ";\n");
        privateWrite("$private/tables", implode("\n", array_keys($existing)) . "\n");
        privateWrite("$private/schema.json", json_encode($existing, JSON_THROW_ON_ERROR));
        $allocated = (int) $db->query('SELECT COALESCE(SUM(data_length + index_length), 0)
            FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
        privateWrite("$private/required-kib", max(524288, (int) ceil(4 * $allocated / 1024)) . "\n");
        exit;
    }

    $stage = 'drained staging data and verified restore coverage';
    $rolloutState = $argv[7];
    $restore = json_decode(file_get_contents("$backup/restore.json"), true, flags: JSON_THROW_ON_ERROR);
    if ($phase === 'baseline') {
        requireCheck(hash_equals($restore['archive'], hash_file('sha256', "$backup/database.sql.gz"))
            && layout($db) === $restore['layout'] && snapshot($db, $restore['layout']) === $restore['rows']);
        privateWrite("$rolloutState/migration-014-backup", basename($backup) . "\n");
        echo "Drained staging schema and data match the privately restored archive.\n";
        exit;
    }
    requireCheck($phase === 'migrate' && trim(file_get_contents("$rolloutState/migration-014-backup")) === basename($backup)
        && !file_exists("$rolloutState/migration-014-started"));

    $stage = 'approved DDL login and exact candidate ledger';
    $ddl = migrationConnection($pinPath);
    verifyTarget($ddl, $pin);
    $runner = new MigrationRunner($ddl, "$candidate/database/migrations", $name);
    $status = $runner->status();
    $before = array_keys($runner->appliedVersions());
    sort($before, SORT_STRING);
    requireCheck(count($before) === 13 && $before === array_keys($status, 'applied', true)
        && array_keys($status, 'pending', true) === [MIGRATION_014]);
    $ddl->exec('SET SESSION lock_wait_timeout = 20, innodb_lock_wait_timeout = 20');
    $stage = 'migration 014 DDL';
    privateWrite("$rolloutState/migration-014-started", gmdate(DATE_ATOM) . "\n");
    requireCheck(($runner->migrate()[MIGRATION_014] ?? null) === 'applied');

    $stage = 'post-migration ledger, recovery defaults and preserved data';
    verifyTarget($db, $pin);
    SchemaReadiness::verify($db, $name, "$candidate/database/migrations", require "$candidate/database/readiness.php");
    $after = layout($db);
    foreach (RECOVERY_TABLES as $table) {
        requireCheck((int) $db->query('SELECT COUNT(*) FROM ' . identifier($table))->fetchColumn() === 0);
        unset($after[$table]);
    }
    requireCheck((int) $db->query('SELECT COUNT(*) FROM users
        WHERE email_verified_at IS NOT NULL OR password_reset_at IS NOT NULL')->fetchColumn() === 0);
    foreach (RECOVERY_COLUMNS as $column) {
        requireCheck(($after['users']['columns'][$column]['Type'] ?? null) === 'datetime(6)'
            && ($after['users']['columns'][$column]['Null'] ?? null) === 'YES');
        unset($after['users']['columns'][$column]);
    }
    requireCheck($after === $restore['layout'] && snapshot($db, $restore['layout'], true) === $restore['rows']);
    privateWrite("$rolloutState/migration-014-verified", gmdate(DATE_ATOM) . "\n");
    echo "Migration 014 applied. Verified the full ledger, empty recovery tables, null user timestamps and preserved original data.\n";
} catch (Throwable) {
    echo "Migration 014 rollout check failed during $stage. Inspect privately before retrying.\n";
    exit(1);
}
