<?php

declare(strict_types=1);

namespace MyFunList\Infrastructure;

use MyFunList\Http\ApiException;
use PDO;

final class AccountQuota
{
    public static function lockOwner(PDO $connection, string $userId): void
    {
        $statement = $connection->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
        $statement->execute([$userId]);
        if ($statement->fetchColumn() === false) {
            throw new ApiException(401, 'unauthenticated', 'Authentication required.');
        }
    }

    public static function requireCapacity(PDO $connection, string $resource, string $userId): void
    {
        $limits = require dirname(__DIR__, 2) . '/config/resource_limits.php';
        [$sql, $label] = match ($resource) {
            'library' => ['SELECT COUNT(*) FROM user_media WHERE user_id = ?', 'Library entries'],
            'lists' => ['SELECT COUNT(*) FROM lists WHERE user_id = ?', 'Custom Lists'],
            'memberships' => ['SELECT COUNT(*) FROM lists l JOIN list_items i ON i.list_id = l.id WHERE l.user_id = ?', 'Custom List memberships'],
            'boards' => ['SELECT COUNT(*) FROM tier_lists WHERE user_id = ?', 'Tier List boards'],
            'covers' => ['SELECT COUNT(*) FROM tier_lists l JOIN tier_list_covers c ON c.list_id = l.id WHERE l.user_id = ?', 'Tier List covers'],
        };
        $statement = $connection->prepare($sql);
        $statement->execute([$userId]);
        $limit = $limits[$resource];
        if ((int) $statement->fetchColumn() >= $limit) {
            if ($resource === 'covers') {
                throw new ApiException(409, 'cover_limit',
                    'Automatic cover storage is full. You can still save this board and download a PNG.');
            }
            throw new ApiException(409, 'resource_limit',
                "This account has reached its limit of $limit $label. Remove an existing one to make room.");
        }
    }

    public static function requireCustomCoverCapacity(
        PDO $connection, string $userId, string $boardId, bool $replacing, int $bytes,
    ): void {
        $limits = require dirname(__DIR__, 2) . '/config/resource_limits.php';
        $statement = $connection->prepare(<<<'SQL'
SELECT COUNT(*), COALESCE(SUM(OCTET_LENGTH(c.png)), 0)
FROM tier_lists l JOIN tier_list_covers c ON c.list_id = l.id
WHERE l.user_id = ? AND l.id <> ? AND c.mode = 'custom'
SQL);
        $statement->execute([$userId, $boardId]);
        [$count, $storedBytes] = $statement->fetch(PDO::FETCH_NUM);
        if ($count >= $limits['custom_covers'] || $storedBytes + $bytes > $limits['custom_cover_bytes']) {
            throw new ApiException(409, 'custom_cover_limit',
                'Custom cover storage is full. Reset another custom cover to make room.');
        }
        if (!$replacing) {
            $statement = $connection->prepare('SELECT COUNT(*) FROM tier_lists l'
                . ' JOIN tier_list_covers c ON c.list_id = l.id WHERE l.user_id = ?');
            $statement->execute([$userId]);
            if ((int) $statement->fetchColumn() >= $limits['covers']) {
                throw new ApiException(409, 'custom_cover_limit',
                    'Tier List cover storage is full. Reset another custom cover to make room.');
            }
        }
    }
}
