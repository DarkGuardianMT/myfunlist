<?php

declare(strict_types=1);

use MyFunList\Config;
use MyFunList\Infrastructure\Database;
use MyFunList\Infrastructure\Migrations\MigrationRunner;
use MyFunList\Infrastructure\Migrations\SchemaReadiness;

function objectExists(PDO $connection, string $query, int $missingObjectError): bool
{
    try {
        $connection->query($query);
        return true;
    } catch (PDOException $error) {
        // Alleen een expliciet ontbrekend object telt als afwezig. Toegangsproblemen blokkeren de controle.
        if (($error->errorInfo[1] ?? null) === $missingObjectError) {
            return false;
        }
        throw $error;
    }
}

if (PHP_SAPI !== 'cli') {
    exit(2);
}

$version014 = '014_add_account_recovery';
$candidate = array_slice($argv, 2);
sort($candidate, SORT_STRING);
$prior = array_values(array_filter($candidate, static fn (string $version): bool => $version < '014_'));
$priorNumbers = array_map(static fn (string $version): int => (int) substr($version, 0, 3), $prior);
if ($priorNumbers !== range(1, 13) || !in_array($version014, $candidate, true)) {
    echo "inventory_invalid\n";
    exit;
}

$identityVerified = false;
try {
    $pinPath = $argv[1];
    if (!is_file($pinPath) || is_link($pinPath)) {
        echo "pin_unavailable\n";
        exit;
    }
    $expected = trim(file_get_contents($pinPath) ?: '');
    if (!preg_match('/^[a-f0-9]{64}$/D', $expected)) {
        echo "pin_unavailable\n";
        exit;
    }

    $backend = getcwd();
    if (!is_file("$backend/.env") || is_link("$backend/.env")) {
        echo "identity_unverified\n";
        exit;
    }
    require "$backend/config/environment.php";
    $environment = $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV');
    $database = Config::database()['database'];
    if ($environment !== 'production' || $database === 'myfunlist_test') {
        echo "identity_unverified\n";
        exit;
    }

    $connection = (new Database())->connect(5);
    if (!hash_equals($expected, (string) $connection->query(SchemaReadiness::TARGET_IDENTITY_QUERY)->fetchColumn())) {
        echo "pin_mismatch\n";
        exit;
    }
    $identityVerified = true;
    $connection->exec('START TRANSACTION READ ONLY');
    $runner = new MigrationRunner($connection, "$backend/database/migrations", $database);
    $applied = array_keys($runner->appliedVersions());
    sort($applied, SORT_STRING);
    $exactLedger = $applied === $prior;
    $solePending = array_values(array_diff($candidate, $applied)) === [$version014];

    // LIMIT 0 verifieert de kolom zonder gebruikersrijen te lezen.
    $objects = [
        objectExists($connection, 'SELECT email_verified_at FROM users LIMIT 0', 1054),
        objectExists($connection, 'SELECT password_reset_at FROM users LIMIT 0', 1054),
        objectExists($connection, 'SHOW CREATE TABLE account_recovery_tokens', 1146),
        objectExists($connection, 'SHOW CREATE TABLE account_mail_queue', 1146),
    ];
    $recorded = in_array($version014, $applied, true);
    $partial = in_array(!$recorded, $objects, true);

    $report = [$exactLedger, $solePending, $partial, ...$objects];
    echo implode(' ', array_map(static fn (bool $present): string => $present ? 'yes' : 'no', $report)), "\n";
} catch (Throwable) {
    echo $identityVerified ? "metadata_unavailable\n" : "identity_unverified\n";
}
