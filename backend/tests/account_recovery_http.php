<?php

declare(strict_types=1);

use MyFunList\Auth\AccountMailWorker;
use MyFunList\Config;
use MyFunList\Infrastructure\AccountRecoveryRepository;
use MyFunList\Infrastructure\Database;
use MyFunList\RateLimit\RateLimiter;

require dirname(__DIR__) . '/config/environment.php';
require __DIR__ . '/support/database.php';
require __DIR__ . '/support/auth_http_client.php';
require __DIR__ . '/support/account_mail_cli.php';

$config = Config::database();
assertSafeTestDatabase($config, $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV'));
$database = new Database();
$pdo = $database->connect();
check($pdo->query('SELECT DATABASE()')->fetchColumn() === 'myfunlist_test', 'Unexpected account recovery test database.');

function startRecoveryServer(string $directory, bool $enabled): array
{
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
    check($socket !== false, 'Could not reserve a recovery HTTP port.');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $url = 'http://' . $address;
    $environment = array_merge(getenv(), array_filter($_ENV, 'is_string'), [
        'APP_ENV' => 'testing', 'DB_DATABASE' => 'myfunlist_test', 'SESSION_SAVE_PATH' => $directory,
        'ACCOUNT_RECOVERY_ENABLED' => $enabled ? 'true' : 'false', 'OPEN_LIBRARY_PILOT_ENABLED' => 'false',
    ]);
    $process = proc_open([PHP_BINARY, '-S', $address, '-t', 'public', 'public/index.php'],
        [0 => ['pipe', 'r'], 1 => ['file', $directory . '/server.log', 'a'], 2 => ['file', $directory . '/server.log', 'a']],
        $pipes, dirname(__DIR__), $environment);
    check(is_resource($process), 'Could not start the recovery HTTP server.');
    fclose($pipes[0]);

    for ($index = 0; $index < 50; $index++) {
        if (@file_get_contents($url . '/api/v1/health') !== false) return [$process, $url];
        usleep(100000);
    }
    proc_terminate($process);
    proc_close($process);
    throw new RuntimeException('Recovery HTTP server did not start.');
}

function mailToken(array $message, string $path): string
{
    $origin = 'https://recovery.example.test';
    $pattern = '~' . preg_quote($origin . $path, '~') . '#token=([a-f0-9]{64})\b~';
    check(preg_match($pattern, $message[2], $matches) === 1, 'Expected a canonical HTTPS fragment link in fake mail.');
    return $matches[1];
}

function resetRace(PDO $lock, array $attempts, string $path): array
{
    $multi = curl_multi_init();
    $handles = [];
    try {
        foreach ($attempts as [$url, $client, $csrfToken, $payload]) {
            $handle = curl_init($url . $path);
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => jsonBody($payload),
                CURLOPT_COOKIE => 'myfunlist_session=' . $client->cookie('myfunlist_session'),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrfToken],
                CURLOPT_TIMEOUT => 8,
            ]);
            curl_multi_add_handle($multi, $handle);
            $handles[] = $handle;
        }
        // Beide servers bereiken dezelfde vergrendelde gebruikersrij vóór de test de write vrijgeeft.
        $deadline = microtime(true) + 4;
        do {
            curl_multi_exec($multi, $running);
            check($running === count($handles), 'A contender finished before both resets reached the user lock.');
            $waiting = 0;
            foreach ($lock->query('SHOW FULL PROCESSLIST')->fetchAll() as $process) {
                if (str_contains((string) $process['Info'], 'SELECT id, email, email_verified_at, session_version, password_reset_at FROM users')
                    && str_contains((string) $process['Info'], 'FOR UPDATE')) $waiting++;
            }
            if ($waiting === count($handles)) break;
            curl_multi_select($multi, 0.02);
        } while (microtime(true) < $deadline);
        check($waiting === count($handles), 'Both reset requests must contend on the database row.');
        $lock->commit();
        $deadline = microtime(true) + 8;
        do {
            curl_multi_exec($multi, $running);
            if ($running) curl_multi_select($multi, 0.05);
        } while ($running && microtime(true) < $deadline);
        check($running === 0, 'Concurrent reset requests did not finish.');
        return array_map(static fn (CurlHandle $handle): int => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $handles);
    } finally {
        if ($lock->inTransaction()) $lock->rollBack();
        foreach ($handles as $handle) curl_multi_remove_handle($multi, $handle);
        curl_multi_close($multi);
    }
}

$directory = dirname(__DIR__) . '/var/recovery-http-' . bin2hex(random_bytes(6));
check(mkdir($directory, 0700, true), 'Could not create isolated recovery test sessions.');
$servers = [];
$suffix = bin2hex(random_bytes(8));
$emails = array_map(static fn (string $prefix): string => "$prefix-$suffix@example.test", ['owner', 'other', 'capped', 'absent']);
[$ownerEmail, $otherEmail, $cappedEmail, $absentEmail] = $emails;
$password = 'original-' . $suffix;
$nextPassword = 'replacement-' . $suffix;
$requestPath = '/api/v1/auth/recovery/request';
$resetPath = '/api/v1/auth/recovery/reset';
$verificationPath = '/api/v1/account/email-verification';
$me = '/api/v1/auth/me';
$login = '/api/v1/auth/login';
$policies = require dirname(__DIR__) . '/config/rate_limits.php';
$mailTime = (new DateTimeImmutable('tomorrow noon UTC'))->getTimestamp();
$limiter = new RateLimiter($database, $policies, clock: static fn (): int => $mailTime);
$clearRequestIp = static fn () => $pdo->exec("DELETE FROM rate_limit_counters WHERE policy = 'reset_request_ip'");
$clearResetSends = static fn () => $pdo->exec("DELETE FROM rate_limit_counters WHERE policy LIKE 'reset_recipient_%'");
$mail = [];
$worker = new AccountMailWorker($database, $limiter, 'https://recovery.example.test',
    static function (string ...$message) use (&$mail): void { $mail[] = $message; });
$failedWorker = new AccountMailWorker($database, $limiter, 'https://recovery.example.test',
    static function (string ...$message) use (&$mail): void {
        $mail[] = $message;
        throw new RuntimeException('Synthetic transport failed after accepting the message.');
    });

try {
    [$servers[], $disabledUrl] = startRecoveryServer($directory, false);
    $disabled = new ApiClient($disabledUrl);
    check($disabled->request('POST', $requestPath, jsonBody(['email' => $ownerEmail]), csrf($disabled))['status'] === 404,
        'The disabled backend must leave recovery routes unavailable.');
    [$servers[], $url] = startRecoveryServer($directory, true);
    [$servers[], $parallelUrl] = startRecoveryServer($directory, true);
    $owner = new ApiClient($url);
    $ownerPeer = new ApiClient($parallelUrl);
    $other = new ApiClient($url);
    $capped = new ApiClient($url);
    $guest = new ApiClient($url);
    $parallelGuest = new ApiClient($parallelUrl);
    $identities = [];
    foreach ([[$owner, $ownerEmail], [$other, $otherEmail], [$capped, $cappedEmail]] as [$client, $email]) {
        $result = $client->request('POST', '/api/v1/auth/register', jsonBody(compact('email', 'password')), csrf($client));
        check($result['status'] === 201, 'Current registration must establish an authenticated account.');
        $identities[] = $result['json']['data']['user']['id'];
    }
    [$ownerId, $otherId, $cappedId] = $identities;
    $ownerCredentials = jsonBody(['email' => $ownerEmail, 'password' => $password]);
    check($ownerPeer->request('POST', $login, $ownerCredentials, csrf($ownerPeer))['status'] === 200,
        'Legacy account must still sign in from a second browser.');
    $ownerCsrf = csrf($owner);
    $otherCsrf = csrf($other);
    $guestCsrf = csrf($guest);
    $parallelCsrf = csrf($parallelGuest);
    check($owner->request('GET', $verificationPath)['json']['data']['verified'] === false, 'New fixture addresses begin unverified.');
    check($guest->request('POST', "$verificationPath/request", jsonBody(['currentPassword' => $password]), $guestCsrf)['status'] === 401,
        'Starting verification must require an account.');
    check($owner->request('POST', "$verificationPath/request", jsonBody(['currentPassword' => $password]))['status'] === 403,
        'Starting verification must require CSRF.');
    check($owner->request('POST', "$verificationPath/request", jsonBody(['currentPassword' => $nextPassword]), $ownerCsrf)['status'] === 422,
        'Starting verification must check the current password.');
    check($worker->drain()['sent'] === 0, 'Rejected verification attempts must never send a link.');
    check($owner->request('POST', "$verificationPath/request", jsonBody(['currentPassword' => $password]), $ownerCsrf)['status'] === 202,
        'A signed-in owner with the current password can start verification.');
    check($worker->drain()['sent'] === 1 && count($mail) === 1 && $mail[0][0] === $ownerEmail,
        'Verification must mail the address stored on the account.');
    $verificationToken = mailToken(array_pop($mail), '/verify-email');
    $verificationBody = jsonBody(['token' => $verificationToken]);
    check($guest->request('POST', "$verificationPath/confirm", $verificationBody, $guestCsrf)['status'] === 401
        && $other->request('POST', "$verificationPath/confirm", $verificationBody, $otherCsrf, $otherId)['status'] === 422,
        'A verification link must not let guests or other accounts prove ownership.');
    check($owner->request('GET', "$verificationPath/confirm")['status'] === 405
        && $owner->request('GET', $verificationPath)['json']['data']['verified'] === false,
        'Opening a verification link must leave it unconsumed.');
    check($ownerPeer->request('POST', "$verificationPath/confirm", $verificationBody, csrf($ownerPeer), $ownerId)['status'] === 204,
        'Another valid session for the same owner can confirm verification.');
    check($owner->request('GET', $verificationPath)['json']['data']['verified'] === true
        && $owner->request('GET', $me)['status'] === 200 && $ownerPeer->request('GET', $me)['status'] === 200,
        'Verification must preserve existing account sessions.');
    check($owner->request('POST', "$verificationPath/confirm", $verificationBody, $ownerCsrf)['status'] === 422,
        'Verification must be single-use.');

    $pdo->prepare('UPDATE users SET email_verified_at = UTC_TIMESTAMP(6) WHERE id = ?')->execute([$cappedId]);
    $clearResetSends();
    for ($attempt = 0; $attempt < 3; $attempt++) $limiter->admit(['reset_recipient_day' => $cappedEmail]);

    $timings = array_fill(0, count($emails), []);
    $sameResponse = null;
    for ($round = 0; $round < 16; $round++) {
        $clearRequestIp();
        for ($offset = 0; $offset < count($emails); $offset++) {
            $group = ($round + $offset) % count($emails);
            $started = hrtime(true);
            $reply = $guest->request('POST', $requestPath, jsonBody(['email' => $emails[$group]]), $guestCsrf);
            $timings[$group][] = (hrtime(true) - $started) / 1e6;
            $cacheHeaders = array_values(array_filter($reply['headers'], static fn ($value) => stripos($value, 'Cache-Control:') === 0));
            $result = [$reply['status'], $reply['body'], $cacheHeaders];
            $sameResponse ??= $result;
            check($result === $sameResponse && $result[0] === 202 && in_array('Cache-Control: private, no-store', $cacheHeaders, true),
                'Eligible, unverified, capped and unknown addresses must have identical reset request responses.');
        }
    }
    foreach ($timings as &$samples) sort($samples);
    unset($samples);
    $medians = array_column($timings, 8);
    $upperSamples = array_column($timings, 14);
    check(max($medians) - min($medians) < 20 && max($upperSamples) - min($upperSamples) < 40,
        'Reset request latency varied materially by account or delivery eligibility.');
    $counts = ['sent' => 0, 'skipped' => 0];
    for ($batch = 0; $batch < 4; $batch++) {
        $result = $worker->drain();
        $counts['sent'] += $result['sent'];
        $counts['skipped'] += $result['skipped'];
    }
    check($counts === ['sent' => 1, 'skipped' => 63] && count($mail) === 1 && $mail[0][0] === $ownerEmail,
        'Only the verified, uncapped recipient may receive a reset link, and repeats must be suppressed.');
    $expiredToken = mailToken(array_pop($mail), '/reset-password');
    $digest = hash('sha256', $expiredToken);
    $stored = $pdo->query("SELECT LOWER(HEX(digest)) AS digest,
        TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(6), expires_at) AS seconds FROM account_recovery_tokens WHERE purpose = 'reset'")->fetch();
    check($stored['digest'] === $digest && $stored['digest'] !== $expiredToken
        && (int) $stored['seconds'] >= 890 && (int) $stored['seconds'] <= 900,
        'The reset link must store only a digest and expire in 15 minutes.');
    $pdo->prepare('UPDATE account_recovery_tokens SET expires_at = UTC_TIMESTAMP(6) WHERE digest = UNHEX(?)')->execute([$digest]);
    $payload = static fn (string $token, string $replacement): array => [
        'token' => $token, 'newPassword' => $replacement, 'confirmPassword' => $replacement,
    ];
    check($guest->request('POST', $resetPath, jsonBody($payload($expiredToken, $nextPassword)), $guestCsrf)['status'] === 422,
        'Expired reset links must fail.');
    $clearResetSends();
    $clearRequestIp();
    check($guest->request('POST', $requestPath, jsonBody(['email' => ' ' . strtoupper($ownerEmail) . ' ']), $guestCsrf)['status'] === 202,
        'Recovery must reuse existing email normalization.');
    check($guest->request('POST', $requestPath, jsonBody(['email' => $absentEmail]), $guestCsrf)['status'] === 202,
        'Queue another request behind the message that will fail.');
    check($failedWorker->drain() === ['sent' => 0, 'failed' => 1, 'skipped' => 0]
        && $worker->drain() === ['sent' => 0, 'failed' => 0, 'skipped' => 1] && count($mail) === 1
        && $owner->request('GET', $me)['status'] === 200,
        'A transport failure must preserve account access, avoid duplicate delivery and leave the rest of the batch queued.');
    $resetToken = mailToken(array_pop($mail), '/reset-password');
    $resetBody = jsonBody($payload($resetToken, $nextPassword));
    check($guest->request('GET', $resetPath)['status'] === 405
        && $guest->request('POST', $resetPath, $resetBody)['status'] === 403
        && $guest->request('POST', $resetPath, jsonBody($payload($verificationToken, $nextPassword)), $guestCsrf)['status'] === 422
        && $guest->request('POST', $resetPath, jsonBody(array_replace($payload($resetToken, $nextPassword),
            ['confirmPassword' => $password])), $guestCsrf)['status'] === 422,
        'A reset requires a matching, purpose-bound token, CSRF, POST, and password confirmation.');

    $recovery = new AccountRecoveryRepository($pdo);
    $outstanding = $recovery->transaction(static fn () => $recovery->issueToken($recovery->lockUser($ownerId), 'reset', 900));
    check($guest->request('POST', $requestPath, jsonBody(['email' => $ownerEmail]), $guestCsrf)['status'] === 202,
        'Queue a reset request before completing the password change.');
    $lock = $database->connect();
    $lock->beginTransaction();
    $query = $lock->prepare('SELECT session_version FROM users WHERE id = ? FOR UPDATE');
    $query->execute([$ownerId]);
    $priorVersion = (int) $query->fetchColumn();
    $candidatePasswords = [$nextPassword, 'alternate-' . $suffix];
    $statuses = resetRace($lock, [
        [$url, $owner, $ownerCsrf, $payload($resetToken, $candidatePasswords[0])],
        [$parallelUrl, $parallelGuest, $parallelCsrf, $payload($outstanding, $candidatePasswords[1])],
    ], $resetPath);
    $winner = array_search(204, $statuses, true);
    sort($statuses);
    check($statuses === [204, 422] && $winner !== false, 'Exactly one concurrent reset may replace the password.');
    check($guest->request('POST', $resetPath, $resetBody, $guestCsrf)['status'] === 422
        && $guest->request('POST', $resetPath, jsonBody($payload($outstanding, $nextPassword)), $guestCsrf)['status'] === 422,
        'Reset completion must invalidate the link used and all other issued reset links.');
    $updated = $pdo->prepare('SELECT session_version, password_hash FROM users WHERE id = ?');
    $updated->execute([$ownerId]);
    $account = $updated->fetch();
    check((int) $account['session_version'] === $priorVersion + 1
        && password_verify($candidatePasswords[$winner], $account['password_hash'])
        && !password_verify($password, $account['password_hash']), 'Only the winning password and one version bump may persist.');
    check($owner->request('GET', $me)['status'] === 401 && $ownerPeer->request('GET', $me)['status'] === 401
        && $other->request('GET', $me)['status'] === 200 && $parallelGuest->request('GET', $me)['status'] === 401,
        'Reset must revoke all owner sessions, preserve other accounts, and never authenticate the caller.');
    check($guest->request('POST', $login, $ownerCredentials, csrf($guest))['status'] === 401
        && $guest->request('POST', $login, jsonBody(['email' => $ownerEmail, 'password' => $candidatePasswords[$winner]]), csrf($guest))['status'] === 200,
        'The user must sign in normally with the winning password.');

    $clearResetSends();
    check($worker->drain() === ['sent' => 1, 'failed' => 0, 'skipped' => 1] && count($mail) === 1
        && $mail[0][1] === 'Your MyFunList password was reset'
        && (int) $pdo->query("SELECT COUNT(*) FROM account_recovery_tokens WHERE purpose = 'reset'")->fetchColumn() === 0,
        'A request queued before the winning reset must not mint a link even when its delivery budget is available.');
    $notice = array_pop($mail);
    check($notice[0] === $ownerEmail && !str_contains($notice[2], $candidatePasswords[$winner])
        && !str_contains($notice[2], '#token='), 'Password-reset notices must be addressed correctly and contain no secrets.');

    $verificationRequest = "$verificationPath/request";
    check($other->request('POST', $verificationRequest, jsonBody(['currentPassword' => $password]), $otherCsrf)['status'] === 202
        && $worker->drain()['sent'] === 1 && count($mail) === 1 && $mail[0][0] === $otherEmail,
        'Issue a verification link to an unverified account before changing its password.');
    $staleVerification = mailToken(array_pop($mail), '/verify-email');
    check($other->request('POST', '/api/v1/account/password',
        jsonBody(['currentPassword' => $password, 'newPassword' => $nextPassword]), $otherCsrf)['status'] === 204,
        'The unverified account must be able to change its password normally.');
    $otherCsrf = csrf($other);
    check($other->request('POST', "$verificationPath/confirm", jsonBody(['token' => $staleVerification]), $otherCsrf)['status'] === 422
        && $other->request('GET', $verificationPath)['json']['data']['verified'] === false,
        'An issued verification link must become unusable after the password changes.');

    // Beide eerder verstuurde verificatielinks tellen mee voor het dagbudget.
    for ($attempt = 2; $attempt < $policies['account_mail_verify_day']['limit']; $attempt++) {
        $limiter->admit(['account_mail_verify_day' => 'global', 'account_mail_total_day' => 'global']);
    }
    $otherVerificationBody = jsonBody(['currentPassword' => $nextPassword]);
    check($other->request('POST', $verificationRequest, $otherVerificationBody, $otherCsrf)['status'] === 202
        && $worker->drain() === ['sent' => 0, 'failed' => 0, 'skipped' => 1] && $mail === [],
        'A full verification delivery budget must suppress a new verification link.');
    $pdo->exec("DELETE FROM rate_limit_counters WHERE policy = 'verify_queue_global'");
    $queuePolicy = $policies['verify_queue_global'];
    $queueTime = time();
    // Vul ook het volgende venster, zodat de HTTP-aanvraag veilig over de tijdgrens kan gaan.
    foreach ([$queueTime, $queueTime + $queuePolicy['window']] as $windowTime) {
        $queueLimiter = new RateLimiter($database, $policies, clock: static fn (): int => $windowTime);
        for ($attempt = 0; $attempt < $queuePolicy['limit']; $attempt++) {
            $queueLimiter->admit(['verify_queue_global' => 'global']);
        }
    }
    $limitedVerification = $other->request('POST', $verificationRequest, $otherVerificationBody, $otherCsrf);
    $retryAfter = 0;
    foreach ($limitedVerification['headers'] as $header) {
        if (preg_match('/^Retry-After: (\d+)$/iD', $header, $match) === 1) $retryAfter = (int) $match[1];
    }
    $queueCounters = array_map('intval', $pdo->query(<<<'SQL'
SELECT request_count FROM rate_limit_counters WHERE policy = 'verify_queue_global' ORDER BY window_start
SQL)->fetchAll(PDO::FETCH_COLUMN));
    check($limitedVerification['status'] === 429
        && ($limitedVerification['json']['error']['code'] ?? null) === 'rate_limited'
        && $retryAfter >= 1 && $retryAfter <= $queuePolicy['window']
        && $queueCounters === [$queuePolicy['limit'], $queuePolicy['limit']]
        && (int) $pdo->query("SELECT COUNT(*) FROM account_mail_queue WHERE purpose = 'verify'")->fetchColumn() === 0,
        'A full shared verification queue budget must reject a new job with Retry-After and preserve the admission counters.');

    $resetRequestBody = jsonBody(['email' => $ownerEmail]);
    $clearRequestIp();
    check($other->request('POST', $requestPath, $resetRequestBody, $otherCsrf)['status'] === 202
        && $worker->drain()['sent'] === 1 && count($mail) === 1 && $mail[0][0] === $ownerEmail,
        'A legitimate password reset must still receive a link when both verification budgets are full.');
    $reservedResetToken = mailToken(array_pop($mail), '/reset-password');
    // De worker heeft drie herstellinks voorbereid, inclusief de mislukte bezorgpoging.
    for ($attempt = 3; $attempt < $policies['account_mail_reset_day']['limit']; $attempt++) {
        $limiter->admit(['account_mail_reset_day' => 'global', 'account_mail_total_day' => 'global']);
    }
    check($parallelGuest->request('POST', $resetPath,
        jsonBody($payload($reservedResetToken, 'reserved-' . $suffix)), $parallelCsrf)['status'] === 204
        && $worker->drain()['sent'] === 1 && count($mail) === 1 && $mail[0][0] === $ownerEmail
        && $mail[0][1] === 'Your MyFunList password was reset',
        'Password reset completion and its notice must succeed after both link budgets fill.');
    array_pop($mail);
    $clearResetSends();
    $clearRequestIp();
    check($other->request('POST', $requestPath, jsonBody(['email' => $ownerEmail]), $otherCsrf)['body'] === $sameResponse[1],
        'A globally suppressed delivery must keep the generic request response.');
    check($worker->drain() === ['sent' => 0, 'failed' => 0, 'skipped' => 1] && $mail === [],
        'A full reset delivery budget must suppress a new reset link.');
    for ($attempt = 0; $attempt < 9; $attempt++) {
        check($other->request('POST', $requestPath, jsonBody(['email' => $absentEmail]), $otherCsrf)['status'] === 202,
            'The public request IP limit must ignore account existence.');
    }
    check($other->request('POST', $requestPath, jsonBody(['email' => $ownerEmail]), $otherCsrf)['status'] === 429,
        'Public reset requests must stop at the IP limit.');
    $worker->drain();

    $pdo->exec("DELETE FROM rate_limit_counters WHERE policy IN ('account_mail_total_day', 'account_mail_reset_day')");
    $clearRequestIp();
    check($parallelGuest->request('POST', $requestPath, jsonBody(['email' => $ownerEmail]), $parallelCsrf)['status'] === 202
        && $worker->drain()['sent'] === 1 && count($mail) === 1,
        'A new request after a completed reset must still issue a link.');
    $laterToken = mailToken(array_pop($mail), '/reset-password');
    for ($attempt = 1; $attempt < $policies['account_mail_total_day']['limit']; $attempt++) {
        $limiter->admit(['account_mail_total_day' => 'global']);
    }
    check($parallelGuest->request('POST', $resetPath,
        jsonBody($payload($laterToken, 'later-' . $suffix)), $parallelCsrf)['status'] === 204,
        'Total mail budget exhaustion must not roll back a valid reset.');
    check($worker->drain() === ['sent' => 0, 'failed' => 0, 'skipped' => 1] && $mail === []
        && $worker->drain() === ['sent' => 0, 'failed' => 0, 'skipped' => 0],
        'A notice deferred by the total quota must not be polled repeatedly before becoming due.');
    $deferred = $pdo->query("SELECT id, available_at > queued_at AS was_deferred,
        TIMESTAMPDIFF(MINUTE, queued_at, expires_at) AS minutes
        FROM account_mail_queue WHERE purpose = 'notice'")->fetch();
    check($deferred !== false && (int) $deferred['was_deferred'] === 1 && (int) $deferred['minutes'] === 2880,
        'A deferred notice must remain queued with a bounded lifetime.');
    $pdo->exec("DELETE FROM rate_limit_counters WHERE policy = 'account_mail_total_day'");
    $pdo->prepare('UPDATE account_mail_queue SET available_at = UTC_TIMESTAMP(6) WHERE id = ?')->execute([$deferred['id']]);
    check($worker->drain()['sent'] === 1 && count($mail) === 1 && $mail[0][0] === $ownerEmail
        && $mail[0][1] === 'Your MyFunList password was reset' && $worker->drain()['sent'] === 0,
        'A deferred notice must be sent once when the budget is available again.');
    array_pop($mail);

    $clearResetSends();
    $clearRequestIp();
    check($parallelGuest->request('POST', $requestPath, $resetRequestBody, $parallelCsrf)['status'] === 202
        && $worker->drain()['sent'] === 1 && count($mail) === 1,
        'Issue a reset link before exercising the dedicated notice limit.');
    $noticeBudgetToken = mailToken(array_pop($mail), '/reset-password');
    $pdo->exec("DELETE FROM rate_limit_counters WHERE policy = 'account_mail_notice_day'");
    for ($attempt = 0; $attempt < $policies['account_mail_notice_day']['limit']; $attempt++) {
        $limiter->admit(['account_mail_notice_day' => 'global']);
    }
    check($parallelGuest->request('POST', $resetPath,
        jsonBody($payload($noticeBudgetToken, 'notice-limit-' . $suffix)), $parallelCsrf)['status'] === 204,
        'An exhausted notice budget must not block password reset completion.');
    check($worker->drain() === ['sent' => 0, 'failed' => 0, 'skipped' => 1] && $mail === [],
        'The notice budget alone must defer a notice even when there is room in the total budget.');
    $noticeId = $pdo->query("SELECT id FROM account_mail_queue WHERE purpose = 'notice' AND available_at > UTC_TIMESTAMP(6)")
        ->fetchColumn();
    check($noticeId !== false, 'The deferred notice must remain in the queue.');
    $clearResetSends();
    check($parallelGuest->request('POST', $requestPath, $resetRequestBody, $parallelCsrf)['status'] === 202
        && $worker->drain()['sent'] === 1 && count($mail) === 1 && $mail[0][0] === $ownerEmail,
        'A full notice budget must leave reset delivery capacity available.');
    mailToken(array_pop($mail), '/reset-password');
    $pdo->exec("DELETE FROM rate_limit_counters WHERE policy = 'account_mail_notice_day'");
    $pdo->prepare('UPDATE account_mail_queue SET available_at = UTC_TIMESTAMP(6) WHERE id = ?')->execute([$noticeId]);
    check($worker->drain()['sent'] === 1 && count($mail) === 1 && $mail[0][0] === $ownerEmail
        && $mail[0][1] === 'Your MyFunList password was reset' && $worker->drain()['sent'] === 0,
        'The notice deferred by its own budget must be delivered once when it is due again.');

    $recovery->enqueue('notice', $ownerEmail, $ownerId);
    $recovery->enqueue('notice', $cappedEmail, $cappedId);
    // De lokale proxy accepteert TCP, maar voltooit geen tunnel. De mailgegevens verlaten het proces niet.
    $proxy = stream_socket_server('tcp://127.0.0.1:0');
    check($proxy !== false, 'Could not reserve the isolated mail proxy.');
    $proxyUrl = 'http://' . stream_socket_get_name($proxy, false);
    $cliEnvironment = [
        'APP_ENV' => 'testing',
        'DB_HOST' => $config['host'],
        'DB_PORT' => (string) $config['port'],
        'DB_DATABASE' => 'myfunlist_test',
        'DB_USERNAME' => $config['username'],
        'DB_PASSWORD' => $config['password'],
        'ACCOUNT_RECOVERY_ENABLED' => 'true',
        'ACCOUNT_MAIL_ENABLED' => 'true',
        'ACCOUNT_MAIL_SCHEDULE_ENABLED' => 'false',
        'ACCOUNT_MAIL_ORIGIN' => 'https://recovery.example.test',
        'ACCOUNT_MAIL_FROM' => 'onboarding@resend.dev',
        'ACCOUNT_MAIL_RESEND_TEST_RECIPIENT' => $ownerEmail,
        'RESEND_API_KEY' => 're_synthetic_key',
        'https_proxy' => $proxyUrl,
        'all_proxy' => $proxyUrl,
        'no_proxy' => 'localhost',
    ];
    $failedSummary = 'Account mail accepted=0 failed=1 skipped=0';
    try {
        check(mailCli($cliEnvironment) === [1, $failedSummary, 'Account mail Resend failure: transport_error curl=28'],
            'The native cURL timeout must fail with only the sanitized diagnostic and counts.');
        $tunnel = @stream_socket_accept($proxy, 0);
        check($tunnel !== false, 'The native transport must reach the isolated loopback proxy.');
        try {
            stream_set_timeout($tunnel, 1);
            check(preg_match('~^CONNECT api\.resend\.com:443 HTTP/1\.[01]\r?\n$~D', (string) fgets($tunnel)) === 1,
                'Only a CONNECT request may reach the isolated proxy before TLS.');
        } finally {
            fclose($tunnel);
        }
        check($pdo->query('SELECT requested_email FROM account_mail_queue')->fetchAll(PDO::FETCH_COLUMN) === [$cappedEmail],
            'The failed job must be consumed and the second job must remain queued.');
    } finally {
        fclose($proxy);
    }
    check(mailCli($cliEnvironment) === [1, $failedSummary,
        'Account mail Resend failure: test_recipient_mismatch'],
        'The next run must handle the remaining job and refuse a recipient outside the test inbox.');
    check(mailCli($cliEnvironment) === [0, 'Account mail accepted=0 failed=0 skipped=0', ''],
        'The CLI must not replay a failed delivery.');

    echo "Account recovery HTTP checks passed, including timing, fake mail budgets, reset races, session isolation, and queue recovery.\n";
} finally {
    foreach ($servers as $server) {
        proc_terminate($server);
        proc_close($server);
    }
    $pdo->prepare('DELETE FROM account_mail_queue WHERE requested_email IN (?, ?, ?, ?)')->execute($emails);
    $pdo->prepare('DELETE FROM users WHERE email IN (?, ?, ?, ?)')->execute($emails);
    $pdo->exec("DELETE FROM rate_limit_counters WHERE policy LIKE 'reset_%' OR policy LIKE 'verify_%' OR policy LIKE 'account_mail_%'");
    foreach (glob($directory . '/*') ?: [] as $path) unlink($path);
    rmdir($directory);
}
