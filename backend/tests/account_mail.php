<?php

declare(strict_types=1);

use MyFunList\Auth\ResendAccountMailTransport;
use MyFunList\Auth\ResendDeliveryFailed;

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/support/auth_http_client.php';
require __DIR__ . '/support/account_mail_cli.php';

function expectMailFailure(string $reason, Closure $send): void
{
    try {
        $send();
    } catch (ResendDeliveryFailed $error) {
        check($error->getMessage() === $reason, 'Expected a sanitized Resend failure.');
        return;
    }
    throw new RuntimeException('Expected account mail delivery to fail.');
}

$key = 're_synthetic_key';
$verifiedFrom = 'account@mail.example.test';
$owner = 'owner@example.test';
$tokenLink = 'https://recovery.example.test/reset-password#token=' . str_repeat('b', 64);
$text = "Reset your password:\n$tokenLink";
$accepted = '{"id":"49a3999c-0ce1-4ea6-ab68-afcd6dc2e794"}';
$requests = [];
$post = static function (string $url, array $headers, string $body) use (&$requests, $accepted): array {
    $requests[] = [$url, $headers, json_decode($body, true, flags: JSON_THROW_ON_ERROR)];
    return [200, $accepted];
};
$transport = new ResendAccountMailTransport($key, $verifiedFrom, post: $post);
$transport->send($owner, 'Reset your password', $text);
check($requests === [[
    'https://api.resend.com/emails',
    ['Authorization: Bearer ' . $key, 'Accept: application/json', 'Content-Type: application/json', 'User-Agent: MyFunList/1.0'],
    ['from' => "MyFunList <$verifiedFrom>", 'to' => [$owner], 'subject' => 'Reset your password', 'text' => $text],
]], 'Expected a fixed endpoint, server-side authentication and an unmodified fragment link in the plain-text payload.');

$testTransport = new ResendAccountMailTransport($key, 'onboarding@resend.dev', $owner, $post);
expectMailFailure('test_recipient_mismatch', static fn () => $testTransport->send('other@example.test', 'Verify', $text));
expectMailFailure('invalid_recipient', static fn () => $testTransport->send("$owner,other@example.test", 'Verify', $text));
check(count($requests) === 1, 'An unexpected test recipient must be rejected before the API call.');
$testTransport->send($owner, 'Verify', $text);
check($requests[1][2]['from'] === 'MyFunList <onboarding@resend.dev>' && $requests[1][2]['to'] === [$owner],
    'A domain-free test must send only to the fixture address without rewriting recipients.');

$sensitive = jsonBody(['message' => "$key $owner $tokenLink"]);
foreach ([
    [302, $accepted, 'http_status=302'],
    [403, $sensitive, 'http_status=403'],
    [429, $sensitive, 'http_status=429'],
    [503, $sensitive, 'http_status=503'],
    [200, $sensitive, 'invalid_response'],
    [200, 'not json', 'invalid_response'],
    [200, '{"id":[]}', 'invalid_response'],
] as [$status, $response, $reason]) {
    $attempts = 0;
    $failing = new ResendAccountMailTransport($key, $verifiedFrom,
        post: static function () use (&$attempts, $status, $response): array {
            $attempts++;
            return [$status, $response];
        });
    expectMailFailure($reason, static fn () => $failing->send($owner, 'Reset', $text));
    check($attempts === 1, 'A failed Resend request must not be replayed.');
}

$env = [
    'APP_ENV' => 'testing',
    'DB_HOST' => '127.0.0.1',
    'DB_PORT' => '1',
    'DB_DATABASE' => 'myfunlist_test',
    'DB_USERNAME' => 'unused_fixture',
    'DB_PASSWORD' => 'unused_fixture_password',
    'ACCOUNT_RECOVERY_ENABLED' => 'false',
    'EMAIL_SIGNUP_ENABLED' => 'false',
    'ACCOUNT_MAIL_ENABLED' => 'false',
    'ACCOUNT_MAIL_SCHEDULE_ENABLED' => 'false',
    'ACCOUNT_MAIL_ORIGIN' => 'https://recovery.example.test:8443',
    'ACCOUNT_MAIL_FROM' => 'onboarding@resend.dev',
    'ACCOUNT_MAIL_RESEND_TEST_RECIPIENT' => $owner,
    'RESEND_API_KEY' => $key,
    'RATE_LIMIT_SECRET' => '',
];
$disabled = [0, 'Account mail disabled.', ''];
check(mailCli(array_replace($env, ['RESEND_API_KEY' => ''])) === $disabled,
    'Default-off delivery must exit before checking secrets or accessing storage.');
check(mailCli(array_replace($env, ['ACCOUNT_MAIL_ENABLED' => 'true'])) === $disabled,
    'Delivery alone must leave Account Recovery off.');
$recoveryEnabled = array_replace($env, ['ACCOUNT_RECOVERY_ENABLED' => 'true']);
check(mailCli($recoveryEnabled) === $disabled, 'Account Recovery alone must leave delivery off.');
check(mailCli(array_replace($env, ['EMAIL_SIGNUP_ENABLED' => 'true'])) === $disabled,
    'Email signup alone must leave delivery off.');
check(mailCli(array_replace($recoveryEnabled, ['ACCOUNT_MAIL_ENABLED' => 'true']), '--scheduled') === $disabled,
    'Scheduled runs require a separate opt-in.');
check(mailCli($env, '--check-config') === [0, 'Account mail configuration valid.', ''],
    'Configuration validation must work with delivery disabled and without connecting to a provider or database.');

foreach ([
    ['ACCOUNT_MAIL_ORIGIN' => 'http://recovery.example.test'],
    ['ACCOUNT_MAIL_ORIGIN' => 'https://user@recovery.example.test'],
    ['ACCOUNT_MAIL_ORIGIN' => 'https://recovery.example.test/path'],
    ['ACCOUNT_MAIL_ORIGIN' => 'https://recovery.example.test?query'],
    ['ACCOUNT_MAIL_ORIGIN' => 'https://recovery.example.test#fragment'],
    ['ACCOUNT_MAIL_FROM' => "$verifiedFrom\r\nBcc: other@example.test"],
    ['ACCOUNT_MAIL_FROM' => $verifiedFrom],
    ['RESEND_API_KEY' => "$key\r\nX-Header: value"],
    ['RESEND_API_KEY' => ''],
    ['ACCOUNT_MAIL_RESEND_TEST_RECIPIENT' => ''],
    ['ACCOUNT_MAIL_SCHEDULE_ENABLED' => 'true'],
    ['APP_ENV' => 'production'],
    ['DB_HOST' => 'database.example.test'],
    ['DB_DATABASE' => 'wrong_schema'],
] as $overrides) {
    [$exit, $stdout, $stderr] = mailCli(array_replace($env, $overrides), '--check-config');
    check($exit === 1 && $stdout === '' && $stderr !== '' && !str_contains($stderr, $key) && !str_contains($stderr, $owner),
        'Invalid configuration must fail before delivery with a redacted diagnostic.');
}

$production = array_replace($env, [
    'APP_ENV' => 'production',
    'ACCOUNT_MAIL_FROM' => $verifiedFrom,
    'ACCOUNT_MAIL_RESEND_TEST_RECIPIENT' => '',
    'RATE_LIMIT_SECRET' => str_repeat('x', 32),
]);
check(mailCli($production, '--check-config') === [0, 'Account mail configuration valid.', ''],
    'A regular sender and canonical HTTPS origin must pass offline validation.');
check(mailCli(array_replace($production, ['ACCOUNT_MAIL_FROM' => 'onboarding@resend.dev']), '--check-config')[0] === 1,
    'The Resend test sender requires an isolated, recipient-restricted configuration.');
check(mailCli($env, '--unexpected')[0] === 2, 'Unknown scheduler arguments must fail.');

echo "Account mail CLI and Resend contract checks passed without network or database access.\n";
