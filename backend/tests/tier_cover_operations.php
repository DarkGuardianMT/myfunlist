<?php

declare(strict_types=1);

use MyFunList\Config;
use MyFunList\Infrastructure\Database;
use MyFunList\Infrastructure\TierListCoverDatabasePrerequisites;
use MyFunList\Infrastructure\TierListCoverDiagnostics;
use MyFunList\Infrastructure\TierListCoverQuota;

require dirname(__DIR__) . '/config/environment.php';

function checkCoverOperation(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function expectCoverPrerequisiteFailure(callable $verify, string $message): void
{
    try {
        $verify();
    } catch (RuntimeException|InvalidArgumentException $error) {
        checkCoverOperation(str_contains($error->getMessage(), $message), 'Unexpected cover prerequisite error.');
        return;
    }
    throw new RuntimeException('An invalid cover prerequisite was accepted.');
}

final class FixtureCoverSettings extends PDO
{
    public function __construct(private array $settings, private bool $sessionVariableAvailable = true)
    {
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        checkCoverOperation(str_starts_with($query, 'SELECT @@log_bin AS log_bin, @@session.binlog_format AS binlog_format'),
            'The cover preflight may only read binary logging variables.');
        if (!$this->sessionVariableAvailable && str_contains($query, '@@session.sql_log_bin')) {
            $error = new PDOException('Synthetic private database details.');
            $error->errorInfo = ['HY000', 1193, 'Synthetic'];
            throw $error;
        }
        return new class($this->settings) extends PDOStatement {
            public function __construct(private array $values)
            {
            }

            public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT,
                int $cursorOffset = 0): mixed
            {
                return $this->values;
            }
        };
    }
}

foreach ([
    ['log_bin' => 0, 'binlog_format' => 'STATEMENT', 'sql_log_bin' => 1],
    ['log_bin' => '1', 'binlog_format' => 'STATEMENT', 'sql_log_bin' => '0'],
    ['log_bin' => 'ON', 'binlog_format' => 'ROW', 'sql_log_bin' => 'ON'],
    ['log_bin' => 1, 'binlog_format' => 'MIXED', 'sql_log_bin' => 1],
] as $supported) {
    TierListCoverDatabasePrerequisites::verify(new FixtureCoverSettings($supported));
}
$statement = ['log_bin' => 1, 'binlog_format' => 'STATEMENT'];
expectCoverPrerequisiteFailure(static fn () => TierListCoverDatabasePrerequisites::verify(
    new FixtureCoverSettings($statement + ['sql_log_bin' => 1])), 'incompatible with active STATEMENT binary logging');
expectCoverPrerequisiteFailure(static fn () => TierListCoverDatabasePrerequisites::verify(
    new FixtureCoverSettings($statement, false)), 'incompatible with active STATEMENT binary logging');
TierListCoverDatabasePrerequisites::verify(new FixtureCoverSettings(['log_bin' => 0, 'binlog_format' => 'STATEMENT'], false));
expectCoverPrerequisiteFailure(static fn () => TierListCoverDatabasePrerequisites::verify(
    new FixtureCoverSettings(['log_bin' => 1, 'binlog_format' => '', 'sql_log_bin' => 1])), 'Unable to verify');
expectCoverPrerequisiteFailure(static fn () => TierListCoverDatabasePrerequisites::verify(
    new FixtureCoverSettings($statement + ['sql_log_bin' => null])), 'Unable to verify');

$totalKey = 'TIER_LIST_COVER_TOTAL_BYTES';
$customKey = 'TIER_LIST_COVER_CUSTOM_BYTES';
unset($_ENV[$totalKey], $_ENV[$customKey], $_SERVER[$totalKey], $_SERVER[$customKey]);
putenv($totalKey);
putenv($customKey);
checkCoverOperation(TierListCoverQuota::budgets() === [64 * 1048576, 32 * 1048576], 'Unset budgets must use the pilot defaults.');
foreach (['', ' ', '01', '-1', '+2', '1e6', '1.0', '1000000000000000'] as $invalid) {
    $_ENV[$totalKey] = $invalid;
    expectCoverPrerequisiteFailure(TierListCoverQuota::budgets(...), $totalKey);
}
$_ENV[$totalKey] = '1048576';
expectCoverPrerequisiteFailure(TierListCoverQuota::budgets(...), 'custom cover budget cannot exceed');
$_ENV[$customKey] = '';
expectCoverPrerequisiteFailure(TierListCoverQuota::budgets(...), $customKey);
$_ENV[$totalKey] = $_ENV[$customKey] = '0';
checkCoverOperation(TierListCoverQuota::budgets() === [0, 0], 'Both budgets can explicitly be zero.');
unset($_ENV[$totalKey], $_ENV[$customKey]);

$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mfl-cover-diagnostics-' . bin2hex(random_bytes(8));
checkCoverOperation(mkdir($directory, 0700), 'Could not create the isolated log fixture.');
$previousDirectory = $_ENV['SESSION_SAVE_PATH'] ?? null;
$log = $directory . DIRECTORY_SEPARATOR . 'fixture-error.log';
$oldLog = ini_set('error_log', $log);
$_ENV['SESSION_SAVE_PATH'] = $directory;
try {
    $events = [TierListCoverDiagnostics::CAPACITY, TierListCoverDiagnostics::STORAGE,
        TierListCoverDiagnostics::LOCK_TIMEOUT, TierListCoverDiagnostics::BINLOG];
    foreach ($events as $event) {
        for ($count = 0; $count < 12; $count++) TierListCoverDiagnostics::record($event);
    }
    TierListCoverDiagnostics::record('synthetic-sensitive-content');
    $lines = file($log, FILE_IGNORE_NEW_LINES);
    checkCoverOperation(count($lines) === count($events), 'Repeated diagnostics must share the per-event log window.');
    foreach ($events as $index => $event) {
        checkCoverOperation(str_ends_with($lines[$index], 'Tier List cover: ' . $event),
            'Each log event must contain only the fixed diagnostic label.');
        checkCoverOperation(filesize($directory . DIRECTORY_SEPARATOR . 'cover-diagnostic-' . $event) <= 16,
            'Each throttle file must have bounded size.');
    }
    file_put_contents($directory . DIRECTORY_SEPARATOR . 'cover-diagnostic-' . $events[0], '0');
    TierListCoverDiagnostics::record($events[0]);
    checkCoverOperation(count(file($log, FILE_IGNORE_NEW_LINES)) === count($events) + 1,
        'A later window must log the first new occurrence.');
} finally {
    if ($previousDirectory === null) unset($_ENV['SESSION_SAVE_PATH']);
    else $_ENV['SESSION_SAVE_PATH'] = $previousDirectory;
    ini_set('error_log', (string) $oldLog);
    foreach (glob($directory . DIRECTORY_SEPARATOR . '*') ?: [] as $path) unlink($path);
    rmdir($directory);
}

if (($argv[1] ?? null) === '--binlog-matrix') {
    require __DIR__ . '/support/database.php';
    $config = Config::database();
    assertSafeTestDatabase($config, $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV'));
    $pdo = (new Database())->connect();
    checkCoverOperation($pdo->query('SELECT DATABASE()')->fetchColumn() === 'myfunlist_test'
        && (int) $pdo->query('SELECT @@log_bin')->fetchColumn() === 1,
        'The session logging matrix requires the disposable loopback database started with binary logging.');
    $probe = 'cover_binlog_probe_' . bin2hex(random_bytes(6));
    $pdo->exec("CREATE TABLE $probe (id INT PRIMARY KEY) ENGINE=InnoDB");
    $attemptWrite = static function () use ($pdo, $probe): void {
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->beginTransaction();
        try {
            $pdo->exec("INSERT INTO $probe (id) VALUES (1)");
        } finally {
            $pdo->rollBack();
        }
    };
    try {
        foreach (['ROW', 'MIXED'] as $format) {
            $pdo->exec("SET SESSION binlog_format = '$format'");
            TierListCoverDatabasePrerequisites::verify($pdo);
            $attemptWrite();
        }
        $pdo->exec("SET SESSION binlog_format = 'STATEMENT'");
        expectCoverPrerequisiteFailure(static fn () => TierListCoverDatabasePrerequisites::verify($pdo),
            'incompatible with active STATEMENT binary logging');
        $rejected = false;
        try {
            $attemptWrite();
        } catch (PDOException $error) {
            $rejected = (int) ($error->errorInfo[1] ?? 0) === 1665;
        }
        checkCoverOperation($rejected, 'The fixture must reject a READ COMMITTED write with error 1665.');
        $pdo->exec('SET SESSION sql_log_bin = 0');
        TierListCoverDatabasePrerequisites::verify($pdo);
        $attemptWrite();
    } finally {
        $pdo->exec("DROP TABLE $probe");
    }
    echo "Cover prerequisites passed against binary-logging-enabled disposable MariaDB.\n";
}
echo "Cover operation checks passed (budget parsing, read-only binary logging preflight and bounded diagnostics).\n";
