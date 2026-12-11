<?php

declare(strict_types=1);

namespace MyFunList\Infrastructure;

use PDO;
use PDOStatement;

final class TierListCoverRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public static function referenceSql(string $board, bool $withSources = true, bool $owner = false): string
    {
        $revision = $owner ? "(c.mode = 'custom' OR c.revision = $board.revision)"
            : "c.mode = 'automatic' AND c.revision = $board.revision";
        $match = "FROM tier_list_covers c WHERE c.list_id = $board.id AND $revision";
        return "(SELECT c.cover_id $match) AS cover_id"
            . ($withSources ? ", (SELECT c.sources $match) AS cover_sources" : '')
            . ($owner ? ", (SELECT c.mode $match) AS cover_mode" : '');
    }

    public static function reference(array $row): array
    {
        return ['coverId' => $row['cover_id'] ?? null,
            'coverSources' => empty($row['cover_sources']) ? [] : explode(',', $row['cover_sources'])];
    }

    public function synchronize(string $id, int $revision, string $hash): void
    {
        $kept = $this->run("UPDATE tier_list_covers SET revision = ?
            WHERE list_id = ? AND mode = 'automatic' AND content_hash = ?", [$revision, $id, $hash])->rowCount();
        if ($kept === 0) {
            $this->run("DELETE FROM tier_list_covers WHERE list_id = ? AND mode = 'automatic'", [$id]);
        }
    }

    public function insert(string $id, int $revision, string $hash, array $sources, string $png): string
    {
        $coverId = bin2hex(random_bytes(16));
        $this->run("INSERT INTO tier_list_covers (list_id, cover_id, mode, revision, content_hash, sources, png)
            VALUES (?, ?, 'automatic', ?, ?, ?, ?)", [$id, $coverId, $revision, $hash, implode(',', $sources), $png]);
        return $coverId;
    }

    public function replaceWithCustom(string $id, int $revision, string $png): string
    {
        $coverId = bin2hex(random_bytes(16));
        $hash = hash('sha256', $png, true);
        $updated = $this->run("UPDATE tier_list_covers SET cover_id = ?, mode = 'custom',
            revision = ?, content_hash = ?, sources = '', png = ? WHERE list_id = ?",
            [$coverId, $revision, $hash, $png, $id])->rowCount();
        if ($updated === 0) {
            $this->run("INSERT INTO tier_list_covers (list_id, cover_id, mode, revision, content_hash, sources, png)
                VALUES (?, ?, 'custom', ?, ?, '', ?)", [$id, $coverId, $revision, $hash, $png]);
        }
        return $coverId;
    }

    public function removeCustom(string $id): void
    {
        $this->run("DELETE FROM tier_list_covers WHERE list_id = ? AND mode = 'custom'", [$id]);
    }

    public function owned(string $userId, string $id, string $coverId): string|false
    {
        return $this->run("SELECT c.png FROM tier_list_covers c JOIN tier_lists l ON l.id = c.list_id
            WHERE c.cover_id = ? AND l.id = ? AND l.user_id = ?
              AND (c.mode = 'custom' OR c.revision = l.revision)", [$coverId, $id, $userId])->fetchColumn();
    }

    public function shared(string $token, string $coverId): string|false
    {
        return $this->run("SELECT c.png FROM tier_list_covers c JOIN tier_lists l ON l.id = c.list_id AND l.revision = c.revision
            WHERE c.cover_id = ? AND c.mode = 'automatic'
              AND l.share_token = ? AND l.visibility IN ('unlisted', 'public')", [$coverId, $token])->fetchColumn();
    }

    private function run(string $sql, array $values): PDOStatement
    {
        $statement = $this->connection->prepare($sql);
        $statement->execute($values);
        return $statement;
    }
}
