<?php

declare(strict_types=1);

namespace MyFunList\Auth;

use Closure;
use InvalidArgumentException;
use LogicException;
use MyFunList\Infrastructure\AccountRecoveryRepository;
use MyFunList\Infrastructure\Database;
use MyFunList\Infrastructure\PendingSignupRepository;
use MyFunList\Infrastructure\UserRepository;
use MyFunList\RateLimit\RateLimitExceeded;
use MyFunList\RateLimit\RateLimiter;
use PDO;
use Throwable;

final class AccountMailWorker
{
    private const RESET_LIFETIME = 900;
    private const VERIFY_LIFETIME = 1800;

    /** @param Closure(string, string, string): void $send */
    public function __construct(
        private readonly Database $database,
        private readonly RateLimiter $limiter,
        private readonly string $origin,
        private readonly Closure $send,
    ) {
        if (preg_match('~^https://[a-z0-9.-]+(?::[0-9]{1,5})?$~D', $origin) !== 1
            || filter_var($origin, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('Account email requires a configured HTTPS origin.');
        }
    }

    /** @return array{sent: int, failed: int, skipped: int} */
    public function drain(bool $recoveryEnabled = true, bool $signupEnabled = false): array
    {
        if (PHP_SAPI !== 'cli') {
            throw new LogicException('Account email can only be processed by the CLI.');
        }
        $counts = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
        $connection = $this->database->connect(5);
        $processed = $recoveryEnabled ? $this->drainRecovery($connection, $counts) : 0;
        $signups = new PendingSignupRepository($connection);
        if ($signupEnabled || $signups->tableExists()) {
            $signups->prune();
        }
        if ($signupEnabled && $counts['failed'] === 0) {
            $this->drainSignups($signups, min(5, 20 - $processed), $counts);
        }
        return $counts;
    }

    private function drainRecovery(PDO $connection, array &$counts): int
    {
        $recovery = new AccountRecoveryRepository($connection);
        $recovery->pruneQueue();
        $recovery->pruneTokens();
        for ($count = 0; $count < 20 && ($id = $recovery->nextMailId()) !== null; $count++) {
            $message = $recovery->transaction(
                fn (PDO $connection): ?array => $this->prepareMail($recovery, $connection, $id),
            );
            if (!$this->deliver($message, $counts)) break;
        }
        return $count;
    }

    private function drainSignups(PendingSignupRepository $signups, int $limit, array &$counts): void
    {
        $users = new UserRepository($this->database);
        for ($count = 0; $count < $limit && ($email = $signups->nextEmail()) !== null; $count++) {
            $message = $signups->transaction(function (PDO $connection) use ($signups, $users, $email): ?array {
                $row = $signups->lock($email);
                if ($row === null || $row['token_digest'] !== null) return null;
                if ($users->findByEmail($email) !== null) {
                    $signups->discard($email);
                    return null;
                }
                $token = $signups->issueToken($email);
                if ($token === null) return null;
                try {
                    $this->limiter->admit([
                        'account_mail_total_day' => 'global',
                        'account_mail_signup_day' => 'global',
                        'signup_recipient_day' => $email,
                    ], $connection);
                } catch (RateLimitExceeded) {
                    $signups->discard($email);
                    return null;
                }
                return [$email, 'Create your MyFunList account',
                    "Open this link to create your account within 30 minutes:\n$this->origin/complete-signup#token=$token\n\n"
                    . 'If you did not request an account, you can ignore this email.'];
            });
            if (!$this->deliver($message, $counts)) break;
        }
    }

    private function deliver(?array $message, array &$counts): bool
    {
        if ($message === null) {
            $counts['skipped']++;
            return true;
        }
        try {
            ($this->send)(...$message);
            $counts['sent']++;
            return true;
        } catch (Throwable) {
            // Mogelijk is de mail al bezorgd. Laat het token verlopen en spaar de rest van de wachtrij.
            $counts['failed']++;
            return false;
        }
    }

    private function prepareMail(AccountRecoveryRepository $recovery, PDO $connection, string $id): ?array
    {
        $job = $recovery->lockMail($id);
        if ($job === null) return null;

        try {
            $message = $this->buildMail($recovery, $connection, $job);
        } catch (RateLimitExceeded $error) {
            if ($job['purpose'] === 'notice') {
                $recovery->deferMail($id, $error->retryAfter);
                return null;
            }
            $message = null;
        }

        $recovery->discardMail($id);
        return $message;
    }

    private function buildMail(AccountRecoveryRepository $recovery, PDO $connection, array $job): ?array
    {
        $purpose = $job['purpose'];
        $user = $purpose === 'reset'
            ? $recovery->lockUser($job['requested_email'], byEmail: true)
            : $recovery->lockUser((string) $job['user_id']);
        if ($user === null) return null;

        $email = $user['email'];
        $verified = $user['email_verified_at'] !== null;
        $eligible = match ($purpose) {
            'reset' => $verified && ($user['password_reset_at'] === null || $job['queued_at'] > $user['password_reset_at']),
            'verify' => !$verified && (int) $job['session_version'] === (int) $user['session_version'],
            'notice' => $verified && $job['requested_email'] === $email,
        };
        if (!$eligible) {
            return null;
        }
        if ($purpose !== 'notice' && $recovery->hasLiveToken($user, $purpose)) {
            return null;
        }

        $buckets = ['account_mail_total_day' => 'global'] + match ($purpose) {
            'reset' => ['account_mail_reset_day' => 'global', 'reset_recipient_quarter_hour' => $email, 'reset_recipient_day' => $email],
            'verify' => ['account_mail_verify_day' => 'global', 'verify_recipient_day' => $email],
            'notice' => ['account_mail_notice_day' => 'global'],
        };
        $this->limiter->admit($buckets, $connection);

        if ($purpose === 'notice') {
            return [$email, 'Your MyFunList password was reset',
                'Your MyFunList password was reset. If you did not make this change, secure your email account and request a new reset.'];
        }
        if ($purpose === 'reset') {
            $token = $recovery->issueToken($user, 'reset', self::RESET_LIFETIME);
            return [$email, 'Reset your MyFunList password',
                "Open this link to reset your password within 15 minutes:\n$this->origin/reset-password#token=$token\n\n"
                . 'If you did not request a reset, you can ignore this email.'];
        }
        $token = $recovery->issueToken($user, 'verify', self::VERIFY_LIFETIME);
        return [$email, 'Verify your MyFunList email',
            "Sign in to your account, then open this link to confirm your email within 30 minutes:\n$this->origin/verify-email#token=$token"];
    }
}
