<?php

declare(strict_types=1);

namespace MyFunList\Infrastructure;

use PDO;
use PDOStatement;

final class TierListCoverRepository
{
    public const ACCOUNT_LIMIT = 250;

    public function __construct(private readonly PDO $connection)
    {
    }

    public static function referenceSql(string $board, bool $withSources = true): string
    {
        $match = "FROM tier_list_covers c WHERE c.list_id = $board.id AND c.revision = $board.revision";
        return "(SELECT c.cover_id $match) AS cover_id" . ($withSources ? ", (SELECT c.sources $match) AS cover_sources" : '');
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

    public function lockOwner(string $userId): void
    {
        // Eén uploadtransactie per eigenaar houdt de accountlimiet ook over meerdere borden geldig.
        $this->run('SELECT id FROM users WHERE id = ? FOR UPDATE', [$userId]);
    }

    public function hasCapacity(string $userId): bool
    {
        return (int) $this->run('SELECT COUNT(*) FROM tier_lists l JOIN tier_list_covers c ON c.list_id = l.id
            WHERE l.user_id = ?', [$userId])->fetchColumn() < self::ACCOUNT_LIMIT;
    }

    public function insert(string $id, int $revision, string $hash, array $sources, string $png): string
    {
        $coverId = bin2hex(random_bytes(16));
        $this->run("INSERT INTO tier_list_covers (list_id, cover_id, mode, revision, content_hash, sources, png)
            VALUES (?, ?, 'automatic', ?, ?, ?, ?)", [$id, $coverId, $revision, $hash, implode(',', $sources), $png]);
        return $coverId;
    }

    public function owned(string $userId, string $id, string $coverId): string|false
    {
        return $this->run('SELECT c.png FROM tier_list_covers c JOIN tier_lists l ON l.id = c.list_id AND l.revision = c.revision
            WHERE c.cover_id = ? AND l.id = ? AND l.user_id = ?', [$coverId, $id, $userId])->fetchColumn();
    }

    public function shared(string $token, string $coverId): string|false
    {
        return $this->run("SELECT c.png FROM tier_list_covers c JOIN tier_lists l ON l.id = c.list_id AND l.revision = c.revision
            WHERE c.cover_id = ? AND l.share_token = ? AND l.visibility IN ('unlisted', 'public')", [$coverId, $token])->fetchColumn();
    }

    private function run(string $sql, array $values): PDOStatement
    {
        $statement = $this->connection->prepare($sql);
        $statement->execute($values);
        return $statement;
    }
}
