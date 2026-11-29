<?php

declare(strict_types=1);

namespace MyFunList\Infrastructure;

use PDO;
use PDOStatement;

final class ListShareRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function forOwner(string $kind, string $id, string $userId, bool $lock = false): array|false
    {
        $table = self::table($kind);
        return $this->run("SELECT visibility, share_token FROM $table WHERE id = ? AND user_id = ?"
            . ($lock ? ' FOR UPDATE' : ''), [$id, $userId])->fetch();
    }

    public function byToken(string $kind, string $token): array|false
    {
        $table = self::table($kind);
        // De leesvergrendeling houdt de token geldig totdat de momentopname is opgehaald.
        return $this->run("SELECT id, user_id, title, description, visibility FROM $table"
            . " WHERE share_token = ? AND visibility IN ('unlisted', 'public') LOCK IN SHARE MODE", [$token])->fetch();
    }

    public function write(string $kind, string $id, string $userId, string $visibility, ?string $token): void
    {
        $table = self::table($kind);
        // Zichtbaarheid verandert de bestaande volgorde en bordrevisie niet.
        $this->run("UPDATE $table SET visibility = ?, share_token = ?, updated_at = updated_at WHERE id = ? AND user_id = ?",
            [$visibility, $token, $id, $userId]);
    }

    private function run(string $sql, array $values): PDOStatement
    {
        $statement = $this->connection->prepare($sql);
        $statement->execute($values);
        return $statement;
    }

    private static function table(string $kind): string
    {
        return match ($kind) {
            'lists' => 'lists',
            'tier-lists' => 'tier_lists',
        };
    }
}
