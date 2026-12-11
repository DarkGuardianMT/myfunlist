<?php

declare(strict_types=1);

namespace MyFunList\Infrastructure;

final class TierListCoverDiagnostics
{
    public const CAPACITY = 'global_cover_capacity';
    public const STORAGE = 'cover_storage_failure';
    public const LOCK_TIMEOUT = 'cover_quota_lock_timeout';
    public const BINLOG = 'cover_binlog_incompatible';

    public static function record(string $event): void
    {
        if (!in_array($event, [self::CAPACITY, self::STORAGE, self::LOCK_TIMEOUT, self::BINLOG], true)) return;
        $directory = $_ENV['SESSION_SAVE_PATH'] ?? $_SERVER['SESSION_SAVE_PATH'] ?? getenv('SESSION_SAVE_PATH');
        if (!is_string($directory) || !is_dir($directory)) return;
        $path = $directory . DIRECTORY_SEPARATOR . 'cover-diagnostic-' . $event;
        if (is_link($path)) return;

        // Eén klein bestand per melding deelt de loggrens tussen PHP-processen, ook zonder database.
        $mask = umask(0077);
        try {
            $file = @fopen($path, 'c+b');
        } finally {
            umask($mask);
        }
        if ($file === false) return;
        try {
            if (!@flock($file, LOCK_EX | LOCK_NB)) return;
            $now = time();
            $previous = @fread($file, 16);
            if ($previous === false || $now < (int) $previous + 60) return;
            $stamp = (string) $now;
            if (@rewind($file) && @ftruncate($file, 0)
                && @fwrite($file, $stamp) === strlen($stamp) && @fflush($file)) {
                error_log('Tier List cover: ' . $event);
            }
        } finally {
            fclose($file);
        }
    }
}
