<?php

declare(strict_types=1);

use MyFunList\Auth\AuthenticatedUser;
use MyFunList\Auth\PasswordHasher;
use MyFunList\Auth\ProfileService;
use MyFunList\Config;
use MyFunList\Http\ApiException;
use MyFunList\Infrastructure\Database;
use MyFunList\Infrastructure\UserRepository;

require dirname(__DIR__, 2) . '/config/environment.php';
require __DIR__ . '/database.php';

assertSafeTestDatabase(Config::database(), $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV'));
$database = new Database();
$connection = $database->connect();
if ($connection->query('SELECT DATABASE()')->fetchColumn() !== 'myfunlist_test') {
    throw new RuntimeException('Username worker selected the wrong database.');
}
$profiles = new ProfileService(new UserRepository($database), new PasswordHasher());
echo "ready\n";
flush();
if (trim(fgets(STDIN) ?: '') !== 'go') exit(1);
try {
    $profiles->update(new AuthenticatedUser($argv[1]), [
        'displayName' => 'Race winner', 'username' => $argv[2], 'visibility' => 'public', 'avatarUrl' => null, 'biography' => null,
    ]);
    echo "saved\n";
} catch (ApiException $error) {
    if ($error->status !== 409 || $error->errorCode !== 'username_in_use') throw $error;
    echo "conflict\n";
}
