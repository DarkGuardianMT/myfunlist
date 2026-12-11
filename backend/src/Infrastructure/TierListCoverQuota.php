<?php

declare(strict_types=1);

namespace MyFunList\Infrastructure;

use MyFunList\Http\ApiException;
use InvalidArgumentException;
use PDO;
use PDOException;

final class TierListCoverQuota
{
    public static function requireCapacity(PDO $connection, int $totalDelta, int $customDelta): void
    {
        if ($totalDelta <= 0 && $customDelta <= 0) return;

        try {
            [$totalLimit, $customLimit] = self::budgets();
        } catch (InvalidArgumentException) {
            throw self::unavailable();
        }

        // De transactievergrendeling bij READ COMMITTED maakt de vorige upload zichtbaar.
        try {
            $locked = $connection->query('SELECT id FROM tier_list_cover_quota WHERE id = 1 FOR UPDATE')->fetchColumn();
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) === 1205) {
                throw self::unavailable(TierListCoverDiagnostics::LOCK_TIMEOUT);
            }
            throw $error;
        }
        if ($locked === false) {
            throw self::unavailable();
        }
        $usage = $connection->query('SELECT mode, SUM(png_bytes) FROM tier_list_covers
            FORCE INDEX (idx_tier_list_cover_mode_bytes) GROUP BY mode')->fetchAll(PDO::FETCH_KEY_PAIR);
        $total = array_sum($usage);
        $custom = (int) ($usage['custom'] ?? 0);
        if (($totalDelta > 0 && $total + $totalDelta > $totalLimit)
            || ($customDelta > 0 && $custom + $customDelta > $customLimit)) {
            TierListCoverDiagnostics::record(TierListCoverDiagnostics::CAPACITY);
            throw new ApiException(409, 'global_cover_capacity',
                'Tier List cover storage is full. Existing covers and board rankings are preserved.');
        }
    }

    public static function unavailable(string $event = TierListCoverDiagnostics::STORAGE): ApiException
    {
        TierListCoverDiagnostics::record($event);
        return new ApiException(503, 'cover_storage_unavailable', 'Cover storage is temporarily unavailable. Try again later.');
    }

    public static function budgets(): array
    {
        $defaults = require dirname(__DIR__, 2) . '/config/resource_limits.php';
        $total = self::limit('TIER_LIST_COVER_TOTAL_BYTES', $defaults['global_cover_bytes']);
        $custom = self::limit('TIER_LIST_COVER_CUSTOM_BYTES', $defaults['global_custom_cover_bytes']);
        if ($custom > $total) {
            throw new InvalidArgumentException('The custom cover budget cannot exceed the total cover budget.');
        }
        return [$total, $custom];
    }

    private static function limit(string $name, int $default): int
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
        if ($value === false) return $default;
        if (!is_string($value) || preg_match('/^(0|[1-9][0-9]{0,14})$/D', $value) !== 1) {
            throw new InvalidArgumentException("Invalid cover storage budget: $name. Use a nonnegative decimal integer of at most 15 digits.");
        }
        return (int) $value;
    }
}
