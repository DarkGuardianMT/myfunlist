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
        $cover = $kind === 'tier-lists' ? ', ' . TierListCoverRepository::referenceSql($table, withSources: false) : '';
        // De leesvergrendeling houdt de token geldig totdat de momentopname is opgehaald.
        return $this->run("SELECT id, user_id, title, description, visibility$cover FROM $table"
            . " WHERE share_token = ? AND visibility IN ('unlisted', 'public') LOCK IN SHARE MODE", [$token])->fetch();
    }

    public function write(string $kind, string $id, string $userId, string $visibility, ?string $token): void
    {
        $table = self::table($kind);
        $isPublic = (int) ($visibility === 'public');
        // Zichtbaarheid verandert de bestaande volgorde en bordrevisie niet.
        $this->run("UPDATE $table SET
            published_at = CASE WHEN CAST(? AS UNSIGNED) = 1 THEN COALESCE(published_at, UTC_TIMESTAMP(6)) END,
            visibility = ?, share_token = ?, updated_at = updated_at WHERE id = ? AND user_id = ?",
            [$isPublic, $visibility, $token, $id, $userId]);
    }

    public function countPublic(string $kind, string $userId): int
    {
        $table = self::table($kind);
        return (int) $this->run("SELECT COUNT(*) FROM $table WHERE user_id = ? AND visibility = 'public' AND share_token IS NOT NULL",
            [$userId])->fetchColumn();
    }

    public function publicPage(string $kind, string $userId, ?string $after, int $pageSize): array
    {
        $table = self::table($kind);
        $count = self::itemCountSql($kind, 'l');
        $cursor = $after === null ? '' : ' AND l.id < CAST(? AS UNSIGNED)';
        $cover = $kind === 'tier-lists' ? ', ' . TierListCoverRepository::referenceSql('l') : '';
        $values = $after === null ? [$userId] : [$userId, $after];
        return $this->run("SELECT l.id, l.share_token, l.title, l.description, ($count) AS item_count$cover
            FROM $table l WHERE l.user_id = ? AND l.visibility = 'public' AND l.share_token IS NOT NULL$cursor
            ORDER BY l.id DESC LIMIT $pageSize", $values)->fetchAll();
    }

    public static function itemCountSql(string $kind, string $listAlias): string
    {
        return $kind === 'lists'
            ? "SELECT COUNT(*) FROM list_items li JOIN user_media um ON um.id = li.user_media_id AND um.user_id = $listAlias.user_id
               WHERE li.list_id = $listAlias.id"
            : "SELECT COUNT(*) FROM tier_list_items i WHERE i.list_id = $listAlias.id";
    }

    public function publicArtwork(string $kind, array $ids): array
    {
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        // De lijst-ID's komen uit dezelfde leestransactie. Haal hoogstens drie kaarten per lijst op.
        $ranked = $kind === 'lists'
            ? "SELECT li.list_id, um.media_id, NULL AS custom_artwork, NULL AS custom_type, NULL AS custom_title,
                      ROW_NUMBER() OVER (PARTITION BY li.list_id ORDER BY li.added_at DESC, li.user_media_id DESC) AS sample_position
               FROM list_items li JOIN lists l ON l.id = li.list_id
               JOIN user_media um ON um.id = li.user_media_id AND um.user_id = l.user_id
               WHERE li.list_id IN ($placeholders)"
            : "SELECT i.list_id, i.media_id, i.custom_artwork, i.custom_type, i.custom_title,
                      ROW_NUMBER() OVER (PARTITION BY i.list_id ORDER BY t.position, i.position) AS sample_position
               FROM tier_list_items i JOIN tier_list_tiers t ON t.list_id = i.list_id AND t.tier_key = i.tier_key
               WHERE i.list_id IN ($placeholders)";
        return $this->run("SELECT s.list_id, s.custom_artwork, s.custom_type, s.custom_title,
                   m.source, m.media_type, m.title, m.metadata
            FROM ($ranked) s LEFT JOIN media m ON m.id = s.media_id
            WHERE s.sample_position <= 3 ORDER BY s.list_id, s.sample_position",
            $ids)->fetchAll();
    }

    public function publicTierColors(array $ids): array
    {
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        return $this->run("SELECT list_id, color FROM tier_list_tiers
            WHERE list_id IN ($placeholders) AND position < 4 ORDER BY list_id, position", $ids)->fetchAll();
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
