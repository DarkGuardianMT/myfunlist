<?php

declare(strict_types=1);

namespace MyFunList\Auth;

use MyFunList\Http\ApiException;

final class ProfileRules
{
    private const USERNAME_HINT = 'Use 3 to 30 letters, numbers, or underscores.';
    private const RESERVED = ['admin', 'administrator', 'support', 'system', 'myfunlist'];

    public static function username(mixed $input): ?string
    {
        if (!is_string($input) || preg_match('/^[A-Za-z0-9_]{3,30}$/D', $input) !== 1) {
            return null;
        }
        return strtolower($input);
    }

    public static function checkedUsername(mixed $input): string
    {
        $name = self::username($input)
            ?? throw self::invalid(['username' => self::USERNAME_HINT]);
        if (in_array($name, self::RESERVED, true)) {
            throw self::invalid(['username' => 'This username is reserved.']);
        }
        return $name;
    }

    public static function displayName(mixed $name): ?string
    {
        if ($name === null) return null;
        $name = is_string($name) ? preg_replace('/^\s+|\s+$/u', '', $name) : null;
        if (!is_string($name) || $name === '' || preg_match('/\p{C}/u', $name) !== 0
            || preg_match_all('/./us', $name) > 80) {
            throw self::invalid(['displayName' => 'Use 1 to 80 characters without control characters, or clear the name.']);
        }
        return $name;
    }

    public static function settings(array $input): array
    {
        $visibility = $input['visibility'];
        if (!in_array($visibility, ['private', 'public'], true)) {
            throw self::invalid(['visibility' => 'Choose Private or Public.']);
        }
        $username = $input['username'];
        if ($username !== null) {
            $username = self::checkedUsername($username);
        } elseif ($visibility === 'public') {
            throw self::invalid(['username' => 'Choose a username before making your profile Public.']);
        }

        $biography = $input['biography'];
        if ($biography !== null) {
            $biography = is_string($biography) ? str_replace(["\r\n", "\r"], "\n", $biography) : false;
            if (!is_string($biography) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $biography)
                || preg_match_all('/./us', $biography) > 500) {
                throw self::invalid(['biography' => 'Use up to 500 characters of plain text.']);
            }
        }

        $avatar = $input['avatarUrl'];
        if ($avatar !== null && !self::validAvatar($avatar)) {
            throw self::invalid(['avatarUrl' => 'Enter an HTTPS image URL on a public domain without credentials.']);
        }
        return ['username' => $username, 'biography' => $biography, 'avatarUrl' => $avatar, 'visibility' => $visibility];
    }

    private static function validAvatar(mixed $input): bool
    {
        if (!is_string($input) || strlen($input) > 2048 || preg_match('/[^\x21-\x7e]|\\\\/', $input)
            || filter_var($input, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $url = parse_url($input);
        if (strtolower($url['scheme'] ?? '') !== 'https' || isset($url['user']) || isset($url['pass'])
            || preg_match('~^https://[a-z0-9.-]+(?::[0-9]+)?(?:[/?#]|$)~i', $input) !== 1) {
            return false;
        }
        $host = strtolower($url['host'] ?? '');
        if (str_ends_with($host, '.')) $host = substr($host, 0, -1);
        return preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $host) === 1
            && preg_match('/(?:^|\.)(?:localhost|local|localdomain|internal|lan|home|corp|home\.arpa)$/D', $host) === 0;
    }

    public static function invalid(array $fields): ApiException
    {
        return new ApiException(422, 'validation_error', 'Check the supplied fields.', $fields);
    }
}
