<?php

declare(strict_types=1);

use MyFunList\Auth\AccountMailWorker;
use MyFunList\Auth\ResendAccountMailTransport;
use MyFunList\Auth\ResendDeliveryFailed;
use MyFunList\Config;
use MyFunList\Infrastructure\Database;
use MyFunList\RateLimit\RateLimiter;

if (PHP_SAPI !== 'cli') {
    exit(2);
}
$mode = $argv[1] ?? '';
if ($argc > 2 || !in_array($mode, ['', '--scheduled', '--check-config'], true)) {
    fwrite(STDERR, "Usage: php backend/bin/account-mail.php [--scheduled|--check-config]\n");
    exit(2);
}

// PHP- en providerfouten kunnen adressen, configuratie of mailinhoud bevatten.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
ini_set('zend.exception_ignore_args', '1');

$backend = dirname(__DIR__);
try {
    require $backend . '/config/environment.php';
} catch (Throwable) {
    fwrite(STDERR, "Account mail startup failed. Check private configuration and dependencies.\n");
    exit(1);
}

try {
    $value = static fn (string $key): string => (string) ($_ENV[$key] ?? $_SERVER[$key] ?? getenv($key));
    $recoveryEnabled = $value('ACCOUNT_RECOVERY_ENABLED') === 'true';
    $signupEnabled = $value('EMAIL_SIGNUP_ENABLED') === 'true';
    if ($mode !== '--check-config' && ((!$recoveryEnabled && !$signupEnabled)
        || $value('ACCOUNT_MAIL_ENABLED') !== 'true'
        || ($mode === '--scheduled' && $value('ACCOUNT_MAIL_SCHEDULE_ENABLED') !== 'true'))) {
        echo "Account mail disabled.\n";
        exit(0);
    }

    $testRecipient = $value('ACCOUNT_MAIL_RESEND_TEST_RECIPIENT');
    $testing = $value('APP_ENV') === 'testing';
    $dbConfig = Config::database();
    if ($testing && $testRecipient === '') {
        throw new InvalidArgumentException('Account mail in APP_ENV=testing requires a Resend test recipient.');
    }
    if ($testRecipient !== '' && (!$testing || !in_array($dbConfig['host'], ['127.0.0.1', 'localhost'], true)
        || $dbConfig['database'] !== 'myfunlist_test' || $value('ACCOUNT_MAIL_SCHEDULE_ENABLED') === 'true')) {
        throw new InvalidArgumentException('Resend test delivery requires an isolated loopback test database and scheduling off.');
    }
    if (!$testing && strlen($value('RATE_LIMIT_SECRET')) < 32) {
        throw new InvalidArgumentException('Account mail requires the shared RATE_LIMIT_SECRET.');
    }
    if (!extension_loaded('curl')) {
        throw new InvalidArgumentException('Account mail requires the PHP cURL extension.');
    }
    $transport = new ResendAccountMailTransport(
        $value('RESEND_API_KEY'),
        $value('ACCOUNT_MAIL_FROM'),
        $testRecipient === '' ? null : $testRecipient,
    );
    $database = new Database();
    $worker = new AccountMailWorker(
        $database,
        new RateLimiter($database, require $backend . '/config/rate_limits.php'),
        $value('ACCOUNT_MAIL_ORIGIN'),
        static function (string $recipient, string $subject, string $text) use ($transport): void {
            try {
                $transport->send($recipient, $subject, $text);
            } catch (Throwable $error) {
                $reason = $error instanceof ResendDeliveryFailed ? $error->getMessage() : 'unexpected_error';
                fwrite(STDERR, 'Account mail Resend failure: ' . $reason . "\n");
                throw $error;
            }
        },
    );
    if ($mode === '--check-config') {
        echo "Account mail configuration valid.\n";
        exit(0);
    }
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
} catch (Throwable) {
    fwrite(STDERR, "Account mail startup failed. Check private configuration and dependencies.\n");
    exit(1);
}

try {
    $counts = $worker->drain($recoveryEnabled, $signupEnabled);
    printf("Account mail accepted=%d failed=%d skipped=%d\n", $counts['sent'], $counts['failed'], $counts['skipped']);
    exit($counts['failed'] === 0 ? 0 : 1);
} catch (Throwable) {
    fwrite(STDERR, "Account mail worker failed. Check database connectivity, schema and rate-limit storage.\n");
    exit(1);
}
