<?php

declare(strict_types=1);

namespace MyFunList\Auth;

use MyFunList\Http\ApiException;
use MyFunList\Infrastructure\AccountRecoveryRepository;
use MyFunList\Infrastructure\Database;
use MyFunList\Infrastructure\UserRepository;
use MyFunList\RateLimit\RateLimitExceeded;
use MyFunList\RateLimit\RateLimiter;
use PDO;

final class AccountRecoveryService
{
    public function __construct(
        private readonly Database $database,
        private readonly UserRepository $users,
        private readonly PasswordHasher $passwords,
        private readonly RateLimiter $limiter,
    ) {
    }

    public function requestReset(array $input): void
    {
        $email = AuthService::normalizeEmail($input['email'] ?? null);
        if ($email === null || array_keys($input) !== ['email']) {
            throw new ApiException(422, 'validation_error', 'Enter a valid email address.');
        }

        $recovery = $this->repository();
        try {
            $recovery->transaction(function (PDO $connection) use ($recovery, $email): void {
                $this->limiter->admit(['reset_queue_global' => 'global'], $connection);
                $recovery->pruneQueue();
                // Alleen de bezorgtaak onderzoekt de gebruiker en de bezorglimieten.
                $recovery->enqueue('reset', $email);
            });
        } catch (RateLimitExceeded) {
            // De gedeelde wachtrijlimiet verandert het openbare antwoord niet.
        }
    }

    public function resetPassword(array $input): void
    {
        $digest = self::tokenDigest($input, ['token', 'newPassword', 'confirmPassword']);
        $password = $input['newPassword'] ?? null;
        if (!is_string($password) || !$this->passwords->acceptsLength($password)) {
            throw new ApiException(422, 'validation_error', 'Use a password between 12 and 128 characters.');
        }
        if ($password !== ($input['confirmPassword'] ?? null)) {
            throw new ApiException(422, 'validation_error', 'New passwords do not match.');
        }

        $recovery = $this->repository();
        $id = $recovery->tokenOwner($digest, 'reset') ?? throw self::invalidLink();
        $recovery->transaction(function (PDO $connection) use ($recovery, $id, $digest, $password): void {
            // Serialiseer vervanging, uitgifte en verbruik onder dezelfde gebruikersrij.
            $user = $recovery->lockUser($id);
            if ($user === null || $user['email_verified_at'] === null || !$recovery->hasLiveToken($user, 'reset', $digest)) {
                throw self::invalidLink();
            }
            if (!$this->users->replacePassword($id, (int) $user['session_version'], $this->passwords->hash($password), $connection)) {
                throw self::invalidLink();
            }
            $recovery->recordPasswordReset($id);
            $recovery->discardTokens($id, 'reset');
            $recovery->enqueue('notice', $user['email'], $id);
        });
    }

    public function verificationStatus(AuthenticatedUser $identity): bool
    {
        return $this->repository()->isVerified($identity->id, self::sessionVersion($identity));
    }

    public function requestVerification(AuthenticatedUser $identity, array $input): void
    {
        $version = self::sessionVersion($identity);
        $password = $input['currentPassword'] ?? null;
        if (!is_string($password) || $password === '' || array_keys($input) !== ['currentPassword']) {
            throw new ApiException(422, 'validation_error', 'Enter your current password.');
        }
        $hash = $this->users->passwordHashForSession($identity->id, $version);
        if ($hash === null) {
            throw new ApiException(401, 'unauthenticated', 'Authentication required.');
        }
        if (!$this->passwords->verify($password, $hash)) {
            throw new ApiException(422, 'validation_error', 'Current password is incorrect.');
        }
        $recovery = $this->repository();
        $recovery->transaction(function (PDO $connection) use ($recovery, $identity, $version): void {
            $this->limiter->admit(['verify_queue_global' => 'global'], $connection);
            $recovery->pruneQueue();
            $recovery->enqueue('verify', null, $identity->id, $version);
        });
    }

    public function confirmVerification(AuthenticatedUser $identity, array $input): void
    {
        $digest = self::tokenDigest($input, ['token']);
        $recovery = $this->repository();
        $version = self::sessionVersion($identity);
        $recovery->transaction(function () use ($recovery, $identity, $version, $digest): void {
            $user = $recovery->lockUser($identity->id);
            if ($user === null || (int) $user['session_version'] !== $version || $user['email_verified_at'] !== null
                || !$recovery->hasLiveToken($user, 'verify', $digest)) {
                throw self::invalidLink();
            }
            $recovery->verifyEmail($identity->id);
            $recovery->discardTokens($identity->id, 'verify');
        });
    }

    private function repository(): AccountRecoveryRepository
    {
        return new AccountRecoveryRepository($this->database->connect());
    }

    private static function sessionVersion(AuthenticatedUser $identity): int
    {
        return $identity->sessionVersion ?? throw new ApiException(401, 'unauthenticated', 'Authentication required.');
    }

    private static function tokenDigest(array $input, array $fields): string
    {
        $token = $input['token'] ?? null;
        if (array_diff(array_keys($input), $fields) !== [] || !is_string($token) || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            throw self::invalidLink();
        }
        return hash('sha256', $token);
    }

    private static function invalidLink(): ApiException
    {
        return new ApiException(422, 'invalid_account_link', 'This link is invalid or has expired.');
    }
}
