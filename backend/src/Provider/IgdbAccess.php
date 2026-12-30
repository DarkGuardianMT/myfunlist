<?php

declare(strict_types=1);

namespace MyFunList\Provider;

use MyFunList\Domain\IgdbPresentation;

final class IgdbAccess
{
    public static function allows(?string $userId): bool
    {
        if ($userId === null || !IgdbPresentation::enabled()) return false;
        $key = 'IGDB_TESTER_USER_IDS';
        $ids = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        return is_string($ids) && strlen($ids) <= 419
            && preg_match('/^[1-9][0-9]{0,19}(?:,[1-9][0-9]{0,19}){0,19}$/D', $ids) === 1
            && in_array($userId, explode(',', $ids), true);
    }
}
