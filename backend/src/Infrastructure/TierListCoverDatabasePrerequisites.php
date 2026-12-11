<?php

declare(strict_types=1);

namespace MyFunList\Infrastructure;

use PDO;
use PDOException;
use RuntimeException;

final class TierListCoverDatabasePrerequisites
{
    public static function verify(PDO $connection): void
    {
        $sql = 'SELECT @@log_bin AS log_bin, @@session.binlog_format AS binlog_format';
        try {
            $settings = $connection->query($sql . ', @@session.sql_log_bin AS sql_log_bin')->fetch();
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) !== 1193) throw $error;
            // Zonder sessievariabele geldt de globale loggingstatus.
            $settings = $connection->query($sql)->fetch();
        }
        $global = self::switchValue($settings['log_bin'] ?? null);
        $session = self::switchValue(is_array($settings) && array_key_exists('sql_log_bin', $settings) ? $settings['sql_log_bin'] : 1);
        $format = strtoupper((string) ($settings['binlog_format'] ?? ''));
        if ($global === null || $session === null || !in_array($format, ['ROW', 'MIXED', 'STATEMENT'], true)) {
            throw new RuntimeException('Unable to verify the effective binary logging configuration for cover writes.');
        }
        if ($global && $session && $format === 'STATEMENT') {
            throw new RuntimeException('Cover writes require READ COMMITTED and are incompatible with active STATEMENT binary logging.');
        }
    }

    private static function switchValue(mixed $value): ?bool
    {
        return match ($value) {
            1, '1', 'ON' => true,
            0, '0', 'OFF' => false,
            default => null,
        };
    }
}
