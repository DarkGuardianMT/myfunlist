<?php

declare(strict_types=1);

use MyFunList\Auth\AccountMailWorker;
use MyFunList\Auth\PasswordHasher;
use MyFunList\Config;
use MyFunList\Infrastructure\AccountRecoveryRepository;
use MyFunList\Infrastructure\Database;
use MyFunList\Infrastructure\PendingSignupRepository;
use MyFunList\RateLimit\RateLimiter;

require dirname(__DIR__) . '/config/environment.php';
require __DIR__ . '/support/database.php';
require __DIR__ . '/support/auth_http_client.php';
require __DIR__ . '/support/account_http.php';

assertSafeTestDatabase(Config::database(), $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV'));
$database = new Database();
$pdo = $database->connect();
check($pdo->query('SELECT DATABASE()')->fetchColumn() === 'myfunlist_test', 'Unexpected signup test database.');
$directory = dirname(__DIR__) . '/var/signup-http-' . bin2hex(random_bytes(6));
check(mkdir($directory, 0700, true), 'Could not create isolated signup test sessions.');

$suffix = bin2hex(random_bytes(8));
$emails = array_map(static fn (string $purpose): string => "$purpose-$suffix@example.test",
    ['new', 'legacy', 'expiry', 'duplicate', 'failed', 'capped', 'ip-first', 'ip-second', 'ip-third', 'ip-blocked']);
[$new, $legacy, $expiry, $duplicate, $failed, $capped, $ipFirst, $ipSecond, $ipThird, $ipBlocked] = $emails;
$password = 'fixture-password-' . $suffix;
$legacyHash = (new PasswordHasher())->hash($password);
$request = '/api/v1/auth/register/request';
$complete = '/api/v1/auth/register/complete';
$login = '/api/v1/auth/login';
$flags = ['EMAIL_SIGNUP_ENABLED' => 'true', 'ACCOUNT_MAIL_ENABLED' => 'true', 'ACCOUNT_RECOVERY_ENABLED' => 'true'];
$servers = [];
$mail = [];
$clock = (new DateTimeImmutable('tomorrow noon UTC'))->getTimestamp();
$policies = require dirname(__DIR__) . '/config/rate_limits.php';
$limiter = new RateLimiter($database, $policies, clock: static fn (): int => $clock);
$worker = new AccountMailWorker($database, $limiter, 'https://signup.example.test',
    static function (string ...$message) use (&$mail): void { $mail[] = $message; });
$failingWorker = new AccountMailWorker($database, $limiter, 'https://signup.example.test',
    static function (): never { throw new RuntimeException('Synthetic transport failure'); });
$sendSignup = static fn (): array => $worker->drain(recoveryEnabled: false, signupEnabled: true);
$tokenFrom = static function (array $message, string $recipient): string {
    check($message[0] === $recipient && preg_match(
        '~https://signup\.example\.test/complete-signup#token=([a-f0-9]{64})\b~',
        $message[2], $matches,
    ) === 1, 'Expected a signup message with the configured HTTPS fragment link.');
    return $matches[1];
};
$account = $pdo->prepare('SELECT * FROM users WHERE email = ?');
$findAccount = static function (string $email) use ($account): array|false {
    $account->execute([$email]);
    return $account->fetch();
};
$post = static fn (ApiClient $client, string $path, array $data): array => $client->request('POST', $path, jsonBody($data), csrf($client));
$enqueue = static fn (ApiClient $client, string $email): array => $post($client, $request, ['email' => $email]);
$submit = static fn (ApiClient $client, string $token, string $candidate): array => $post($client, $complete, ['token' => $token, 'password' => $candidate]);
$expire = $pdo->prepare('UPDATE pending_signups SET expires_at = UTC_TIMESTAMP(6) - INTERVAL 1 SECOND WHERE email = ?');
$pending = $pdo->prepare('SELECT HEX(token_digest) FROM pending_signups WHERE email = ?');
$seedUser = $pdo->prepare('INSERT INTO users (email, password_hash) VALUES (?, ?)');
$clearIpLimits = static fn () => $pdo->exec("DELETE FROM rate_limit_counters WHERE policy IN ('register_ip', 'signup_request_ip_day')");

try {
    $seedUser->execute([$legacy, $legacyHash]);
    $legacyBefore = $findAccount($legacy);
    [$servers[], $disabledUrl] = startAccountServer($directory, ['EMAIL_SIGNUP_ENABLED' => 'true']);
    $legacyClient = new ApiClient($disabledUrl);
    check($enqueue($legacyClient, $new)['status'] === 404
        && $submit($legacyClient, str_repeat('a', 64), $password)['status'] === 404,
        'The signup feature alone must leave both endpoints unavailable with delivery off.');
    check($post($legacyClient, $login, ['email' => strtoupper($legacy), 'password' => $password])['status'] === 200,
        'An unverified legacy user must log in with the original password while signup is disabled.');
    $legacyCookie = $legacyClient->cookie('myfunlist_session');

    [$servers[], $url] = startAccountServer($directory, $flags);
    [$servers[], $parallelUrl] = startAccountServer($directory, $flags);
    $guest = new ApiClient($url);
    $peer = new ApiClient($parallelUrl);
    check($post($guest, '/api/v1/auth/register', ['email' => $new, 'password' => $password])['status'] === 404,
        'The old direct account creation path must be unavailable.');
    check($guest->request('POST', $request, jsonBody(['email' => $new]))['status'] === 403
        && $guest->request('POST', $complete, jsonBody(['token' => str_repeat('a', 64), 'password' => $password]))['status'] === 403,
        'Both signup endpoints must require CSRF.');
    check($guest->request('POST', $request, '{', csrf($guest))['status'] === 400
        && $enqueue($guest, 'invalid email')['status'] === 422, 'Invalid signup requests must be rejected.');
    $clearIpLimits();
    $requested = $enqueue($guest, '  ' . strtoupper($new) . '  ');
    $existing = $enqueue($guest, $legacy);
    check($requested['status'] === 202 && $requested['body'] === $existing['body']
        && preg_grep('/^Cache-Control: private, no-store$/i', $requested['headers']) !== [],
        'Existing and new addresses must receive the same non-cacheable acknowledgment.');
    check($enqueue($guest, $new)['body'] === $requested['body'] && $findAccount($new) === false
        && $guest->request('GET', '/api/v1/auth/me')['status'] === 401, 'Email requests must create neither accounts nor sessions.');
    check($worker->drain()['sent'] === 0 && $mail === [], 'A recovery-only worker must leave signups queued.');
    check($sendSignup() === ['sent' => 1, 'failed' => 0, 'skipped' => 1] && count($mail) === 1,
        'Only one link may be issued to the normalized new address.');
    $token = $tokenFrom($mail[0], $new);
    $pending->execute([$new]);
    check(strtolower($pending->fetchColumn()) === hash('sha256', $token), 'Only the token digest may be stored.');
    $clearIpLimits();
    check($enqueue($guest, $new)['status'] === 202 && $sendSignup()['sent'] === 0,
        'A repeated request must preserve the live link and avoid another send.');
    check($guest->request('GET', $complete)['status'] === 405
        && $submit($guest, $token, 'short')['status'] === 422 && $findAccount($new) === false,
        'Opening the link or entering an invalid password must leave the token unused.');

    $lock = $database->connect();
    $lock->beginTransaction();
    $lock->prepare('SELECT email FROM pending_signups WHERE email = ? FOR UPDATE')->execute([$new]);
    $passwords = [$password, 'alternate-password-' . $suffix];
    $statuses = accountRowRace($lock, [
        [$url, $guest, csrf($guest), ['token' => $token, 'password' => $passwords[0]]],
        [$parallelUrl, $peer, csrf($peer), ['token' => $token, 'password' => $passwords[1]]],
    ], $complete, 'SELECT token_digest FROM pending_signups');
    $winner = array_search(201, $statuses, true);
    sort($statuses);
    $created = $findAccount($new);
    check($statuses === [201, 422] && $winner !== false && $created !== false
        && $created['email_verified_at'] !== null && (int) $created['session_version'] === 1
        && password_verify($passwords[$winner], $created['password_hash']), 'Exactly one concurrent completion may create a verified user.');
    check($submit($guest, $token, $password)['status'] === 422 && $findAccount($new) === $created
        && $guest->request('GET', '/api/v1/auth/me')['status'] === 401,
        'Replay must leave the account untouched and completion must leave the guest unauthenticated.');
    check($post($guest, $login, ['email' => $new, 'password' => $passwords[$winner]])['status'] === 200,
        'Verified accounts must use the existing login path.');
    $clearIpLimits();

    check($enqueue($guest, $expiry)['status'] === 202 && $sendSignup()['sent'] === 1, 'Queue an expiry fixture.');
    $expiredToken = $tokenFrom(end($mail), $expiry);
    $expire->execute([$expiry]);
    check($submit($peer, $expiredToken, $password)['status'] === 422 && $findAccount($expiry) === false,
        'An expired proof must never create a user.');
    check($enqueue($peer, $expiry)['status'] === 202 && $sendSignup()['sent'] === 1
        && $tokenFrom(end($mail), $expiry) !== $expiredToken && $submit($peer, $expiredToken, $password)['status'] === 422,
        'An expired signup can be requested again without reviving the old link.');

    check($enqueue($peer, $duplicate)['status'] === 202 && $sendSignup()['sent'] === 1, 'Issue a link before a conflicting account exists.');
    $duplicateToken = $tokenFrom(end($mail), $duplicate);
    $seedUser->execute([$duplicate, $legacyHash]);
    $existingAccount = $findAccount($duplicate);
    $response = $submit($peer, $duplicateToken, 'different-password');
    check($response['status'] === 422 && $response['json']['error']['code'] === 'invalid_account_link'
        && $findAccount($duplicate) === $existingAccount, 'A duplicate insert must refuse the link and preserve the original account.');

    $clearIpLimits();
    check($enqueue($peer, $failed)['status'] === 202
        && $failingWorker->drain(recoveryEnabled: false, signupEnabled: true)['failed'] === 1,
        'Delivery failures must be recorded without creating an account.');
    check($enqueue($peer, $failed)['status'] === 202 && $sendSignup()['sent'] === 0 && $findAccount($failed) === false,
        'An ambiguous send must never be replayed automatically.');
    $expire->execute([$failed]);
    check($enqueue($peer, $failed)['status'] === 202 && $sendSignup()['sent'] === 1
        && $tokenFrom(end($mail), $failed) !== '', 'A fresh request can recover after the failed link expires.');

    check($legacyClient->request('GET', '/api/v1/auth/me')['status'] === 200
        && $legacyClient->cookie('myfunlist_session') === $legacyCookie && $findAccount($legacy) === $legacyBefore,
        'Signup operations must preserve legacy sessions, password hashes and verification state.');

    $clearIpLimits();
    $realTimeLimiter = new RateLimiter($database, $policies);
    for ($i = 0; $i < 10; $i++) $realTimeLimiter->check('register_ip', '127.0.0.1');
    check($enqueue($peer, $capped)['status'] === 429, 'The hourly signup IP limit must still apply.');

    $clearIpLimits();
    $pdo->exec("DELETE FROM rate_limit_counters WHERE policy IN ('account_mail_total_day', 'account_mail_signup_day', 'signup_queue_minute')");
    foreach ([$ipFirst, $ipSecond, $ipThird] as $email) {
        check($enqueue($guest, $email)['status'] === 202, 'The first three requests from one IP must be accepted.');
    }
    $pdo->exec("DELETE FROM rate_limit_counters WHERE policy = 'register_ip'");
    $blocked = $enqueue($peer, $ipBlocked);
    check($blocked['status'] === 429 && $blocked['json']['error']['code'] === 'rate_limited'
        && preg_grep('/^Retry-After: [1-9][0-9]*$/i', $blocked['headers']) !== [],
        'The daily IP limit must span sessions, PHP servers and hourly windows.');
    $pending->execute([$ipBlocked]);
    check($pending->fetchColumn() === false, 'A request blocked by the daily IP limit must not enter the queue.');
    check($sendSignup() === ['sent' => 3, 'failed' => 0, 'skipped' => 0], 'Only the three admitted addresses may receive mail.');
    $signupAttempts = $pdo->query("SELECT request_count FROM rate_limit_counters WHERE policy = 'account_mail_signup_day'")->fetchColumn();
    check((int) $signupAttempts === 3 && $policies['account_mail_signup_day']['limit'] === 10,
        'One IP must leave seven of the ten signup sends available on the same UTC day.');

    (new PendingSignupRepository($pdo))->enqueue($ipBlocked);
    $expire->execute([$ipBlocked]);
    $expire->execute([$ipFirst]);
    check($worker->drain() === ['sent' => 0, 'failed' => 0, 'skipped' => 0], 'Paused signup must send no mail.');
    foreach ([$ipBlocked, $ipFirst] as $email) {
        $pending->execute([$email]);
        check($pending->fetchColumn() === false, 'Recovery-only runs must prune expired queued requests and issued links.');
    }
    $pending->execute([$ipSecond]);
    check(is_string($pending->fetchColumn()), 'Recovery-only cleanup must preserve an unexpired link.');

    for ($i = 0; $i < 4; $i++) {
        if ($i % 3 === 0) $clearIpLimits();
        check($enqueue($peer, $capped)['status'] === 202 && $sendSignup()['sent'] === (int) ($i < 3),
            'Signup sends must have a separate per-recipient daily limit.');
        $expire->execute([$capped]);
    }

    $pdo->exec("DELETE FROM rate_limit_counters WHERE policy LIKE 'account_mail_%'");
    check($policies['account_mail_total_day']['limit'] === 60
        && $policies['account_mail_verify_day']['limit'] === 10
        && $policies['account_mail_notice_day']['limit'] === 20
        && $policies['account_mail_reset_day']['limit'] === 20,
        'Signup must preserve the sixty daily attempts and all fifty reserved recovery attempts.');
    foreach (['signup', 'verify', 'notice', 'reset'] as $purpose) {
        $bucket = "account_mail_{$purpose}_day";
        $reserved = $policies[$bucket]['limit'];
        if ($purpose === 'reset' || $purpose === 'notice') $reserved--;
        for ($i = 0; $i < $reserved; $i++) {
            $limiter->admit(['account_mail_total_day' => 'global', $bucket => 'global']);
        }
    }
    $recovery = new AccountRecoveryRepository($pdo);
    $recovery->enqueue('reset', $new);
    $recovery->enqueue('notice', $new, (string) $created['id']);
    $expire->execute([$expiry]);
    check($enqueue($peer, $expiry)['status'] === 202 && $worker->drain(signupEnabled: true)
        === ['sent' => 2, 'failed' => 0, 'skipped' => 1], 'A saturated signup quota must preserve reset and notice capacity.');
    check($mail[count($mail) - 2][1] === 'Your MyFunList password was reset'
        && $mail[count($mail) - 1][1] === 'Reset your MyFunList password', 'Due recovery jobs must take priority.');

    echo "Signup HTTP, concurrent token consumption, legacy sessions and isolated delivery budget checks passed.\n";
} finally {
    foreach ($servers as $server) {
        proc_terminate($server);
        proc_close($server);
    }
    $emailPlaceholders = implode(', ', array_fill(0, count($emails), '?'));
    $pdo->prepare("DELETE FROM pending_signups WHERE email IN ($emailPlaceholders)")->execute($emails);
    $pdo->prepare('DELETE FROM account_mail_queue WHERE requested_email = ?')->execute([$new]);
    $pdo->prepare("DELETE FROM users WHERE email IN ($emailPlaceholders)")->execute($emails);
    $pdo->exec("DELETE FROM rate_limit_counters WHERE policy LIKE 'signup_%' OR policy LIKE 'account_mail_%'
        OR policy LIKE 'reset_recipient_%' OR policy = 'register_ip'");
    foreach (glob($directory . '/*') ?: [] as $path) unlink($path);
    rmdir($directory);
}
