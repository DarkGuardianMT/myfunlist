<?php

declare(strict_types=1);

namespace MyFunList\Auth;

use MyFunList\Http\ApiException;
use MyFunList\Infrastructure\UserRepository;

final class AuthService
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly PasswordHasher $passwords,
    ) {
    }

    public function login(array $input): array
    {
        if (array_diff(array_keys($input), ['email', 'password']) !== []) {
            throw new ApiException(401, 'invalid_credentials', 'Invalid email or password.');
        }
        $email = self::normalizeEmail($input['email'] ?? null);
        $password = $input['password'] ?? null;

        if ($email === null || !is_string($password)) {
            throw new ApiException(401, 'invalid_credentials', 'Invalid email or password.');
        }

        $user = $this->users->findByEmail($email);
        if ($user === null || !$this->passwords->verify($password, $user['password_hash'])) {
            throw new ApiException(401, 'invalid_credentials', 'Invalid email or password.');
        }

        $version = (int) $user['session_version'];
        if ($this->passwords->needsRehash($user['password_hash'])) {
            $this->users->rehashPassword($user['id'], $version, $user['password_hash'], $this->passwords->hash($password));
        }

        // Gebruik de versie van het gecontroleerde wachtwoord, nooit een later gelezen versie.
        return ['user' => UserRepository::accountUser($user), 'sessionVersion' => $version];
    }

    public function findById(AuthenticatedUser $identity): ?array
    {
        return $this->users->findById($identity->id);
    }

    public static function normalizeEmail(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $email = strtolower(trim($value));

        return $email !== ''
            && strlen($email) <= 254
            && preg_match('/^[\x00-\x7F]+$/D', $email) === 1
            && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
                ? $email
                : null;
    }
}
