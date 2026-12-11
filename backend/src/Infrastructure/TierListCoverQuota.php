<?php

declare(strict_types=1);

namespace MyFunList\Infrastructure;

use MyFunList\Http\ApiException;
use PDO;

final class TierListCoverQuota
{
    public static function requireCapacity(PDO $connection, int $totalDelta, int $customDelta): void
    {
        if ($totalDelta <= 0 && $customDelta <= 0) return;

        $defaults = require dirname(__DIR__, 2) . '/config/resource_limits.php';
        $totalLimit = self::limit('TIER_LIST_COVER_TOTAL_BYTES', $defaults['global_cover_bytes']);
        $customLimit = self::limit('TIER_LIST_COVER_CUSTOM_BYTES', $defaults['global_custom_cover_bytes']);

        // De transactievergrendeling bij READ COMMITTED maakt de vorige upload zichtbaar.
        if ($connection->query('SELECT id FROM tier_list_cover_quota WHERE id = 1 FOR UPDATE')->fetchColumn() === false) {
            throw self::unavailable();
        }
        $usage = $connection->query('SELECT mode, SUM(png_bytes) FROM tier_list_covers
            FORCE INDEX (idx_tier_list_cover_mode_bytes) GROUP BY mode')->fetchAll(PDO::FETCH_KEY_PAIR);
        $total = array_sum($usage);
        $custom = (int) ($usage['custom'] ?? 0);
        if (($totalDelta > 0 && $total + $totalDelta > $totalLimit)
            || ($customDelta > 0 && $custom + $customDelta > $customLimit)) {
            throw new ApiException(409, 'global_cover_capacity',
                'Tier List cover storage is full. Existing covers and board rankings are preserved.');
        }
    }

    public static function unavailable(): ApiException
    {
        return new ApiException(503, 'cover_storage_unavailable', 'Cover storage is temporarily unavailable. Try again later.');
    }

    private static function limit(string $name, int $default): int
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
        if ($value === false) return $default;
        if (!is_string($value) || preg_match('/^(0|[1-9][0-9]{0,14})$/D', $value) !== 1) {
            throw self::unavailable();
        }
        return (int) $value;
    }
}
