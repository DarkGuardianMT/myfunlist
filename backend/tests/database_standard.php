<?php

declare(strict_types=1);

use MyFunList\Config;
use MyFunList\Infrastructure\Database;

require dirname(__DIR__) . '/config/environment.php';
require __DIR__ . '/support/database.php';

$config = Config::database();
assertSafeTestDatabase($config, $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV'));
$pdo = (new Database())->connect(5);
$info = $pdo->query("SELECT DATABASE() AS db, VERSION() AS version, @@collation_connection AS collation,
    @@session.time_zone AS timezone")->fetch();
if ($info['db'] !== 'myfunlist_test' || !preg_match('/^11\.8\.9-MariaDB(?:-|$)/D', $info['version'])
    || $info['collation'] !== 'utf8mb4_unicode_ci' || $info['timezone'] !== '+00:00'
    || $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES)) {
    throw new RuntimeException('Expected disposable myfunlist_test on MariaDB 11.8.9 with utf8mb4_unicode_ci, native PDO and UTC.');
}
echo "Verified disposable MariaDB 11.8.9, utf8mb4_unicode_ci, native PDO and UTC.\n";
