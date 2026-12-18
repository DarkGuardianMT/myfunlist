<?php

declare(strict_types=1);

namespace MyFunList\Auth;

use MyFunList\Http\ApiException;
use MyFunList\Infrastructure\Database;
use MyFunList\Infrastructure\PendingSignupRepository;
use MyFunList\Infrastructure\UserRepository;
use MyFunList\RateLimit\RateLimitExceeded;
use MyFunList\RateLimit\RateLimiter;
use PDO;

final class SignupService
{
    public function __construct(
        private readonly Database $database,
        private readonly UserRepository $users,
        private readonly PasswordHasher $passwords,
        private readonly RateLimiter $limiter,
    ) {
    }

    public function request(array $input): void
    {
        $email = AuthService::normalizeEmail($input['email'] ?? null);
        if ($email === null || array_keys($input) !== ['email']) {
            throw new ApiException(422, 'validation_error', 'Enter a valid email address.');
        }

        $signups = new PendingSignupRepository($this->database->connect());
        try {
            $signups->transaction(function (PDO $connection) use ($signups, $email): void {
                $this->limiter->admit(['signup_queue_minute' => 'global'], $connection);
                // Alleen de CLI kijkt of het e-mailadres al in gebruik is.
                $signups->enqueue($email);
            });
        } catch (RateLimitExceeded) {
            // De bezorglimieten veranderen de openbare bevestiging niet.
        }
    }

    public function complete(array $input): void
    {
        $token = $input['token'] ?? null;
        if (!is_string($token) || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1
            || array_diff(array_keys($input), ['token', 'password']) !== []) {
            throw self::invalidLink();
        }
        $password = $input['password'] ?? null;
        if (!is_string($password) || !$this->passwords->acceptsLength($password)) {
            throw new ApiException(422, 'validation_error', 'Use a password between 12 and 128 characters.');
        }

        $signups = new PendingSignupRepository($this->database->connect());
        $digest = hash('sha256', $token);
        $email = $signups->tokenEmail($digest) ?? throw self::invalidLink();
        $hash = $this->passwords->hash($password);
        $created = $signups->transaction(function (PDO $connection) use ($signups, $email, $digest, $hash): bool {
            // Controleer de vervaltijd na het verkrijgen van de rijvergrendeling.
            if ($signups->lock($email) === null || !$signups->consume($email, $digest)) {
                return false;
            }
            try {
                $this->users->createVerified($email, $hash, $connection);
                return true;
            } catch (DuplicateEmail) {
                return false;
            }
        });
        if (!$created) throw self::invalidLink();
    }

    private static function invalidLink(): ApiException
    {
        return new ApiException(422, 'invalid_account_link', 'This link is invalid or has expired.');
    }
}
