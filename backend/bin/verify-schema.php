<?php

declare(strict_types=1);

use MyFunList\Config;
use MyFunList\Infrastructure\Database;
use MyFunList\Infrastructure\Migrations\SchemaReadiness;
use MyFunList\Infrastructure\TierListCoverDatabasePrerequisites;
use MyFunList\Infrastructure\TierListCoverQuota;

$coverPrerequisitesOnly = ($argv[1] ?? null) === '--cover-prerequisites';
$offset = (int) $coverPrerequisitesOnly;
if (PHP_SAPI !== 'cli' || $argc !== 3 + $offset) {
    exit(2);
}

$backend = dirname(__DIR__);
try {
    $identityPath = $argv[1 + $offset];
    if (!is_file($identityPath) || is_link($identityPath)) {
        throw new RuntimeException('The independently verified staging database identity file is required.');
    }
    $expected = trim(file_get_contents($identityPath) ?: '');
    if (!preg_match('/^[a-f0-9]{64}$/D', $expected)) {
        throw new RuntimeException('The staging database identity file is invalid.');
    }
    $environmentDirectory = $argv[2 + $offset];
    if (!is_file("$environmentDirectory/.env") || is_link("$environmentDirectory/.env")) {
        throw new RuntimeException('The existing staging environment file is required.');
    }
    require $backend . '/config/environment.php';
    $environment = $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV');
    if ($environment !== 'production') {
        throw new RuntimeException('The staging schema check requires the production application configuration.');
    }
    $database = Config::database()['database'];
    $pdo = (new Database())->connect(5);
    if ($database === 'myfunlist_test' || !hash_equals($expected, (string) $pdo->query(SchemaReadiness::TARGET_IDENTITY_QUERY)->fetchColumn())) {
        throw new RuntimeException('The configured database does not match the approved staging target.');
    }
    try {
        TierListCoverQuota::budgets();
    } catch (InvalidArgumentException $error) {
        throw new RuntimeException($error->getMessage());
    }
    TierListCoverDatabasePrerequisites::verify($pdo);
    if (!$coverPrerequisitesOnly) {
        SchemaReadiness::verify($pdo, $database, "$backend/database/migrations", require "$backend/database/readiness.php");
        echo "Verified database identity, candidate migration ledger and required schema objects.\n";
    }
    echo "Verified candidate cover budgets and READ COMMITTED binary logging compatibility.\n";
} catch (RuntimeException $error) {
    // PDO-fouten kunnen SQL of serverdetails bevatten.
    $safe = get_class($error) === RuntimeException::class;
    fwrite(STDERR, ($safe ? $error->getMessage() : 'Staging database or schema metadata is unavailable.') . "\n");
    exit(1);
} catch (Throwable) {
    fwrite(STDERR, "Unable to verify staging schema. Check private configuration and candidate files.\n");
    exit(1);
}
