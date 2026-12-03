<?php

declare(strict_types=1);

use MyFunList\Config;
use MyFunList\Infrastructure\Database;
use MyFunList\Infrastructure\Migrations\SchemaReadiness;

if (PHP_SAPI !== 'cli' || $argc !== 3) {
    exit(2);
}

$backend = dirname(__DIR__);
try {
    if (!is_file($argv[1]) || is_link($argv[1])) {
        throw new RuntimeException('The independently verified staging database identity file is required.');
    }
    $expected = trim(file_get_contents($argv[1]) ?: '');
    if (!preg_match('/^[a-f0-9]{64}$/D', $expected)) {
        throw new RuntimeException('The staging database identity file is invalid.');
    }
    $environmentDirectory = $argv[2];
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
    SchemaReadiness::verify($pdo, $database, "$backend/database/migrations", require "$backend/database/readiness.php");
    echo "Verified database identity, candidate migration ledger and required schema objects.\n";
} catch (RuntimeException $error) {
    // PDO-fouten kunnen SQL of serverdetails bevatten.
    $safe = get_class($error) === RuntimeException::class;
    fwrite(STDERR, ($safe ? $error->getMessage() : 'Staging database or schema metadata is unavailable.') . "\n");
    exit(1);
} catch (Throwable) {
    fwrite(STDERR, "Unable to verify staging schema. Check private configuration and candidate files.\n");
    exit(1);
}
