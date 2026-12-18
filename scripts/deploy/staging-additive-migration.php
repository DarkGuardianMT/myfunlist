<?php

declare(strict_types=1);

use Dotenv\Dotenv;
use MyFunList\Config;
use MyFunList\Infrastructure\Database;
use MyFunList\Infrastructure\Migrations\MigrationRunner;
use MyFunList\Infrastructure\Migrations\SchemaReadiness;

// Voeg uitsluitend goedgekeurde migraties toe die nieuwe, lege tabellen invoeren.
const ADDITIVE_MIGRATIONS = ['015_create_pending_signups' => ['pending_signups']];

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

function snapshot(PDO $db, array $layout, ?string $migration = null): array
{
    $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
    $db->beginTransaction();
    $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    try {
        $snapshot = [];
        foreach ($layout as $table => $definition) {
            $columns = implode(', ', array_map('identifier', array_keys($definition['columns'])));
            $order = implode(', ', array_map('identifier', $definition['primary']));
            $filter = $migration !== null && $table === 'schema_migrations' ? 'WHERE version <> ?' : '';
            $rows = $db->prepare("SELECT $columns FROM " . identifier($table) . " $filter ORDER BY $order");
            $rows->execute($filter === '' ? [] : [$migration]);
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

function migrationConnection(string $pinPath, string $number): PDO
{
    // Een al ingerichte, tijdelijke DDL-login mag alleen de gebruiker en het wachtwoord vervangen.
    $credentialsFile = dirname($pinPath) . "/myfunlist-staging-$number-ddl.env";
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

function validManagedRestoreName(string $name, string $liveDatabase): bool
{
    return preg_match('/\A(?:[a-zA-Z0-9]+_)?restore(?:014)?\z/', $name) === 1
        && strcasecmp($name, $liveDatabase) !== 0;
}

function managedRestoreGrants(array $grants, string $database): bool
{
    // Een niet-geëscapet liggend streepje in een databasegrant is een wildcard.
    $scope = '`' . str_replace('_', '\\_', $database) . '`.*';
    $privileges = [];
    foreach ($grants as $grant) {
        if (stripos($grant, 'GRANT OPTION') !== false
            || preg_match('/\AGRANT ([A-Z ,]+) ON (\S+) TO [^\r\n]+\z/', $grant, $parts) !== 1) {
            return false;
        }
        if ($parts[1] === 'USAGE' && $parts[2] === '*.*') {
            continue;
        }
        if ($parts[2] !== $scope) {
            return false;
        }
        array_push($privileges, ...explode(', ', $parts[1]));
    }
    return array_diff(['SELECT', 'CREATE', 'INSERT'], $privileges) === []
        && array_diff($privileges, ['SELECT', 'CREATE', 'INSERT', 'REFERENCES']) === [];
}

function managedRestoreConnection(array $live, string $livePin, string $pinPath, string &$stage): array
{
    $stage = 'private managed restore configuration';
    $base = dirname($pinPath) . '/myfunlist-staging-014-restore';
    foreach (["$base.env", "$base.identity"] as $file) {
        requireCheck(is_file($file) && !is_link($file) && (fileperms($file) & 0777) === 0600
            && fileowner($file) === fileowner($pinPath));
    }
    $pin = trim(file_get_contents("$base.identity"));
    $target = Dotenv::parse(file_get_contents("$base.env"));
    requireCheck(count($target) === 3 && isset($target['DB_DATABASE'], $target['DB_USERNAME'], $target['DB_PASSWORD']));
    $name = $target['DB_DATABASE'];
    requireCheck(validManagedRestoreName($name, $live['database'])
        && preg_match('/\A[a-zA-Z0-9_]+\z/', $target['DB_USERNAME']) === 1
        && $target['DB_USERNAME'] !== $live['username'] && $target['DB_PASSWORD'] !== ''
        && preg_match('/\A[a-f0-9]{64}\z/', $pin) === 1 && !hash_equals($livePin, $pin));

    $stage = 'managed restore database identity';
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $live['host'], $live['port'], $name);
    $db = new PDO($dsn, $target['DB_USERNAME'], $target['DB_PASSWORD'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false, PDO::MYSQL_ATTR_MULTI_STATEMENTS => false, PDO::ATTR_TIMEOUT => 5,
    ]);
    verifyTarget($db, $pin);
    requireCheck($db->query('SELECT DATABASE()')->fetchColumn() === $name);

    $stage = 'managed restore login scope';
    [$user, $role] = $db->query('SELECT CURRENT_USER(), CURRENT_ROLE()')->fetch(PDO::FETCH_NUM);
    requireCheck(str_starts_with($user, $target['DB_USERNAME'] . '@') && $role === null
        && managedRestoreGrants($db->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN), $name)
        && $db->query('SHOW GRANTS FOR PUBLIC')->fetchAll(PDO::FETCH_COLUMN) === []);

    $stage = 'empty managed restore database';
    requireCheck($db->query('SHOW FULL TABLES')->fetchAll() === []);
    return [$db, $name, $pin];
}

function restoreDdl(string $ddl, string $table): string
{
    requireCheck(str_starts_with($ddl, 'CREATE TABLE ' . identifier($table) . " (\n")
        && preg_match('/\n\) ENGINE=InnoDB(?: AUTO_INCREMENT=\d+)? DEFAULT CHARSET=\w+(?: COLLATE=\w+)?\z/', $ddl) === 1
        && !str_contains($ddl, '/*'));
    return preg_replace('/(\n\) ENGINE=InnoDB) AUTO_INCREMENT=\d+ /', '$1 ', $ddl);
}

function managedRestoreStatements(string $archive, array $originalDdl): Generator
{
    $stream = gzopen($archive, 'rb');
    requireCheck($stream !== false);
    $created = [];
    $ddl = '';
    $table = '';
    $complete = false;
    // Waarden uit mariadb-dump, zonder functies, variabelen, identifiers of SQL-opdrachten.
    $value = <<<'REGEX'
(?:NULL|0x[0-9a-fA-F]+|-?[0-9]+(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?|'(?:[^'\\\r\n]++|\\[0bnrtZ\\'"])*+')
REGEX;
    $previousLimit = ini_set('pcre.backtrack_limit', '33554432');
    try {
        while (($line = gzgets($stream, 16 * 1024 * 1024)) !== false) {
            requireCheck(str_ends_with($line, "\n"));
            $line = rtrim($line, "\r\n");
            if ($line === '') {
                continue;
            }
            requireCheck(!$complete);
            if ($ddl !== '') {
                $ddl .= "\n$line";
                requireCheck(strlen($ddl) < 1024 * 1024);
                if (!str_ends_with($line, ';')) {
                    continue;
                }
                requireCheck(restoreDdl(substr($ddl, 0, -1), $table) === $originalDdl[$table]);
                yield $ddl;
                $created[$table] = true;
                $ddl = '';
            } elseif (preg_match('/\ACREATE TABLE `([a-zA-Z0-9_]+)` \(\z/', $line, $parts) === 1) {
                $table = $parts[1];
                requireCheck(isset($originalDdl[$table]) && !isset($created[$table]));
                $ddl = $line;
            } elseif (preg_match('/\AINSERT INTO `([a-zA-Z0-9_]+)` VALUES \(' . $value
                . '(?:,' . $value . ')*+\);\z/', $line, $parts) === 1) {
                requireCheck(isset($created[$parts[1]]));
                yield $line;
            } elseif (str_starts_with($line, '-- Dump completed on ')) {
                $complete = true;
            } else {
                // De native client schrijft kop- en slotregels die deze PDO-sessie zelf instelt.
                // Commentaar wordt nooit doorgestuurd, ook niet als MariaDB het kan uitvoeren.
                requireCheck($line === '--' || str_starts_with($line, '-- ')
                    || rtrim($line, ' ') === '/*M!999999\\- enable the sandbox mode */'
                    || preg_match('~\A/\*(?:!\d{5,6}|M!\d{6}) SET [a-zA-Z0-9_@, =\'+:-]+ \*/ *;\z~', $line) === 1);
            }
        }
        requireCheck($complete && $ddl === '' && count($created) === count($originalDdl));
    } finally {
        if ($previousLimit !== false) {
            ini_set('pcre.backtrack_limit', $previousLimit);
        }
        gzclose($stream);
    }
}

function recordVerifiedRestore(PDO $db, string $database, string $live, string $private, string $backup): void
{
    verifyOriginalSchema($db, $database, $live);
    $schema = layout($db);
    requireCheck($schema === json_decode(file_get_contents("$private/schema.json"), true, flags: JSON_THROW_ON_ERROR));
    privateWrite("$backup/restore.json", json_encode([
        'layout' => $schema,
        'rows' => snapshot($db, $schema),
        'archive' => hash_file('sha256', "$backup/database.sql.gz"),
    ], JSON_THROW_ON_ERROR));
}

function migrationStatus(PDO $db, string $database, string $candidate, string $version): array
{
    $runner = new MigrationRunner($db, "$candidate/database/migrations", $database);
    $status = $runner->status();
    $applied = array_keys($runner->appliedVersions());
    sort($applied, SORT_STRING);
    $prior = array_values(array_filter(array_keys($status), static fn (string $file): bool => $file < $version));
    $numbers = array_map(static fn (string $file): int => (int) substr($file, 0, 3), $prior);
    $tables = $db->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()')
        ->fetchAll(PDO::FETCH_COLUMN);
    return [
        $numbers === range(1, (int) substr($version, 0, 3) - 1) && $applied === $prior,
        array_keys($status, 'pending', true) === [$version],
        array_intersect(ADDITIVE_MIGRATIONS[$version], $tables) !== [],
    ];
}

if (defined('MYFUNLIST_STAGING_MIGRATION_LIBRARY') && MYFUNLIST_STAGING_MIGRATION_LIBRARY === true) {
    return;
}

if (PHP_SAPI !== 'cli' || $argc < 8
    || !in_array($argv[1], ['status', 'backup', 'managed-target', 'managed-restore', 'baseline', 'migrate'], true)
    || !isset(ADDITIVE_MIGRATIONS[$argv[2]])) {
    exit(2);
}
[, $phase, $version, $candidate, $live, $pinPath, $private, $backup] = $argv;
$number = substr($version, 0, 3);
$stage = 'private staging configuration and database pin';
try {
    requireCheck(is_file("$live/.env") && !is_link("$live/.env")
        && is_file($pinPath) && !is_link($pinPath) && (fileperms($pinPath) & 0777) === 0600);
    $pin = trim(file_get_contents($pinPath));
    requireCheck(preg_match('/^[a-f0-9]{64}$/D', $pin) === 1);
    $environmentDirectory = $live;
    require "$candidate/config/environment.php";
    $value = static fn (string $key): mixed => $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
    requireCheck($value('APP_ENV') === 'production');
    foreach (['ACCOUNT_RECOVERY_ENABLED', 'EMAIL_SIGNUP_ENABLED', 'ACCOUNT_MAIL_ENABLED', 'ACCOUNT_MAIL_SCHEDULE_ENABLED'] as $flag) {
        requireCheck(in_array($value($flag), [false, '', 'false'], true));
    }
    $config = Config::database();
    $name = $config['database'];
    identifier($name);
    requireCheck(!in_array(strtolower($name), ['myfunlist_test', 'mysql', 'sys', 'information_schema', 'performance_schema'], true));

    $db = (new Database())->connect(5);
    verifyTarget($db, $pin);
    if ($phase === 'status') {
        echo implode(' ', array_map(static fn (bool $present): string => $present ? 'yes' : 'no',
            migrationStatus($db, $name, $candidate, $version))), "\n";
        exit;
    }
    verifyOriginalSchema($db, $name, $live);

    if ($phase === 'managed-target' || $phase === 'managed-restore') {
        [$restore, $target, $restorePin] = managedRestoreConnection($config, $pin, $pinPath, $stage);
        if ($phase === 'managed-target') {
            echo "Managed restore target verified for identity, scoped login and empty schema.\n";
            exit;
        }

        $stage = 'managed restore archive and SQL validation';
        $archive = "$backup/database.sql.gz";
        $hash = hash_file('sha256', $archive);
        requireCheck(hash_equals($pin, trim(file_get_contents("$backup/database.identity")))
            && hash_equals($hash . '  database.sql.gz', trim(file_get_contents("$archive.sha256"))));
        requireCheck((int) $db->query('SELECT COUNT(*) FROM information_schema.key_column_usage
            WHERE table_schema = DATABASE() AND BINARY referenced_table_schema <> BINARY DATABASE()')->fetchColumn() === 0);
        $db->exec("SET SESSION sql_quote_show_create = 1, sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");
        $originalDdl = [];
        $layout = json_decode(file_get_contents("$private/schema.json"), true, flags: JSON_THROW_ON_ERROR);
        foreach (array_keys($layout) as $table) {
            $ddl = $db->query('SHOW CREATE TABLE ' . identifier($table))->fetch(PDO::FETCH_NUM)[1];
            $originalDdl[$table] = restoreDdl($ddl, $table);
        }
        $packetLimit = (int) $restore->query('SELECT @@max_allowed_packet')->fetchColumn();
        foreach (managedRestoreStatements($archive, $originalDdl) as $statement) {
            // Controleer SQL en de pakketgrootte voordat de eerste tabel wordt aangemaakt.
            requireCheck(strlen($statement) + 1 <= $packetLimit);
        }
        requireCheck(hash_equals($hash, hash_file('sha256', $archive)));

        $stage = 'managed restore import and verification';
        requireCheck($restore->query('SHOW FULL TABLES')->fetchAll() === []);
        // De dump bevat berekende waarden; de native sessiemodus laat MariaDB die opnieuw berekenen.
        // De vergelijking met de stilgezette bron controleert daarna elke waarde.
        $restore->exec("SET SESSION time_zone = '+00:00', collation_connection = 'utf8mb4_unicode_ci',
            sql_mode = 'NO_AUTO_VALUE_ON_ZERO,NO_ENGINE_SUBSTITUTION', foreign_key_checks = 0");
        foreach (managedRestoreStatements($archive, $originalDdl) as $statement) {
            $restore->exec($statement);
        }
        $restore->exec('SET SESSION foreign_key_checks = 1');
        requireCheck(hash_equals($hash, hash_file('sha256', $archive)));
        verifyTarget($restore, $restorePin);
        recordVerifiedRestore($restore, $target, $live, $private, $backup);
        echo "Managed restore verified for archive, original schema and ledger. Private row digests recorded.\n";
        exit;
    }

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
    $rolloutState = $argv[8];
    $restore = json_decode(file_get_contents("$backup/restore.json"), true, flags: JSON_THROW_ON_ERROR);
    if ($phase === 'baseline') {
        requireCheck(hash_equals($restore['archive'], hash_file('sha256', "$backup/database.sql.gz"))
            && layout($db) === $restore['layout'] && snapshot($db, $restore['layout']) === $restore['rows']);
        privateWrite("$rolloutState/migration-$number-backup", basename($backup) . "\n");
        echo "Drained staging schema and data match the privately restored archive.\n";
        exit;
    }
    requireCheck($phase === 'migrate' && trim(file_get_contents("$rolloutState/migration-$number-backup")) === basename($backup)
        && !file_exists("$rolloutState/migration-$number-started"));

    $stage = 'approved DDL login and exact candidate ledger';
    $ddl = migrationConnection($pinPath, $number);
    verifyTarget($ddl, $pin);
    requireCheck(migrationStatus($ddl, $name, $candidate, $version) === [true, true, false]);
    $runner = new MigrationRunner($ddl, "$candidate/database/migrations", $name);
    $ddl->exec('SET SESSION lock_wait_timeout = 20, innodb_lock_wait_timeout = 20');
    $stage = "migration $number DDL";
    privateWrite("$rolloutState/migration-$number-started", gmdate(DATE_ATOM) . "\n");
    requireCheck(($runner->migrate()[$version] ?? null) === 'applied');

    $stage = 'post-migration ledger, empty new tables and preserved data';
    verifyTarget($db, $pin);
    SchemaReadiness::verify($db, $name, "$candidate/database/migrations", require "$candidate/database/readiness.php");
    $after = layout($db);
    foreach (ADDITIVE_MIGRATIONS[$version] as $table) {
        requireCheck((int) $db->query('SELECT COUNT(*) FROM ' . identifier($table))->fetchColumn() === 0);
        unset($after[$table]);
    }
    requireCheck($after === $restore['layout'] && snapshot($db, $restore['layout'], $version) === $restore['rows']);
    privateWrite("$rolloutState/migration-$number-verified", gmdate(DATE_ATOM) . "\n");
    echo "Migration $number applied. Verified the full ledger, empty new tables and preserved original data.\n";
} catch (Throwable) {
    echo "Migration $number rollout check failed during $stage. Inspect privately before retrying.\n";
    exit(1);
}
