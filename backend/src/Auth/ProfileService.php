<?php

declare(strict_types=1);

namespace MyFunList\Auth;

use MyFunList\Http\ApiException;
use MyFunList\Infrastructure\UserRepository;
use PDOException;

final class ProfileService
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly PasswordHasher $passwords,
    ) {
    }

    public function profile(AuthenticatedUser $identity): array
    {
        return $this->users->profileForId($identity->id)
            ?? throw new ApiException(401, 'unauthenticated', 'Authentication required.');
    }

    public function availability(AuthenticatedUser $identity, mixed $input): array
    {
        $username = ProfileRules::checkedUsername($input);
        return ['username' => $username, 'available' => $this->users->usernameAvailable($username, $identity->id)];
    }

    public function update(AuthenticatedUser $identity, array $input): array
    {
        $keys = array_keys($input);
        if ($keys === ['displayName']) {
            $this->users->updateDisplayName($identity->id, ProfileRules::displayName($input['displayName']));
            return ['user' => $this->profile($identity)['user']];
        }

        $fields = ['displayName', 'username', 'biography', 'avatarUrl', 'visibility'];
        if (count($keys) !== count($fields) || array_diff($keys, $fields) !== []) {
            throw ProfileRules::invalid(['displayName' => 'Send a display name or all public profile settings.']);
        }
        $name = ProfileRules::displayName($input['displayName']);
        $settings = ProfileRules::settings($input);
        try {
            return $this->users->updateProfile($identity->id, $name, $settings)
                ?? throw new ApiException(401, 'unauthenticated', 'Authentication required.');
        } catch (PDOException $exception) {
            // Alleen de gebruikersnaam kan bij deze UPDATE een unieke sleutel raken.
            if ((int) ($exception->errorInfo[1] ?? 0) !== 1062) throw $exception;
            throw new ApiException(409, 'username_in_use', 'This username is already in use.', [
                'username' => 'This username is already in use.',
            ]);
        }
    }

    public function changePassword(AuthenticatedUser $identity, array $input): int
    {
        if (array_diff(array_keys($input), ['currentPassword', 'newPassword']) !== []) {
            throw new ApiException(422, 'validation_error', 'Check the supplied fields.', [
                'password' => 'Supply only current and new passwords.',
            ]);
        }
        $current = $input['currentPassword'] ?? null;
        $new = $input['newPassword'] ?? null;
        $fields = [];
        if (!is_string($current) || $current === '') {
            $fields['currentPassword'] = 'Enter your current password.';
        }
        if (!is_string($new) || !$this->passwords->acceptsLength($new)) {
            $fields['newPassword'] = 'Use a password between 12 and 128 characters.';
        }
        if ($fields !== []) {
            throw new ApiException(422, 'validation_error', 'Check the supplied fields.', $fields);
        }

        $version = $identity->sessionVersion;
        $hash = $version === null ? null : $this->users->passwordHashForSession($identity->id, $version);
        if ($hash === null) {
            throw new ApiException(401, 'unauthenticated', 'Authentication required.');
        }
        if (!$this->passwords->verify($current, $hash)) {
            throw new ApiException(422, 'validation_error', 'Check the supplied fields.', [
                'currentPassword' => 'Current password is incorrect.',
            ]);
        }

        if (!$this->users->replacePassword($identity->id, $version, $this->passwords->hash($new))) {
            throw new ApiException(401, 'unauthenticated', 'Authentication required.');
        }
        return $version + 1;
    }
}
