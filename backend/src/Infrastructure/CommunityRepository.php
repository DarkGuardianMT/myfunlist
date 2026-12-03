<?php

declare(strict_types=1);

namespace MyFunList\Infrastructure;

use PDO;

final class CommunityRepository
{
    // Migratie 009 valideert publieke gebruikersnamen. Tokens moeten ook het formaat van de deelroute volgen.
    private const PUBLIC_PROFILE = "u.profile_visibility = 'public' AND u.username IS NOT NULL AND u.profile_published_at IS NOT NULL";
    private const PUBLIC_LIST = "l.visibility = 'public' AND l.published_at IS NOT NULL AND l.share_token REGEXP '^[a-f0-9]{64}$'";
    private const USERNAME = 'CONVERT(u.username USING utf8mb4) COLLATE utf8mb4_unicode_ci';

    public function __construct(private readonly PDO $connection)
    {
    }

    public function people(string $query, string $sort, int $limit, int $offset, bool $tierListsEnabled): array
    {
        $lists = self::PUBLIC_LIST;
        $tierCount = $tierListsEnabled ? ", (SELECT COUNT(*) FROM tier_lists l WHERE l.user_id = p.id AND $lists) AS tier_count" : '';
        $username = self::USERNAME;
        $candidates = "SELECT u.id, u.username, u.display_name, u.biography, u.avatar_url,
            COALESCE(u.display_name, $username) AS sort_name, u.profile_published_at AS published_at,
            COALESCE(u.public_profile_updated_at, u.profile_published_at) AS recent_at";
        [$window, $order, $values] = $this->window(
            $candidates, 'FROM users u', self::PUBLIC_PROFILE, [$username, 'u.display_name'], $query, $sort, $limit, $offset,
        );
        return $this->read("SELECT p.*, (SELECT COUNT(*) FROM lists l WHERE l.user_id = p.id AND $lists) AS custom_count $tierCount
            FROM ($window) p ORDER BY $order", $values);
    }

    public function lists(string $kind, string $query, string $media, string $sort, int $limit, int $offset): array
    {
        $custom = $kind === 'lists';
        $table = $custom ? 'lists' : 'tier_lists';
        $username = self::USERNAME;
        $published = 'GREATEST(l.published_at, u.profile_published_at)';
        $cover = $custom ? '' : ', ' . TierListCoverRepository::referenceSql('l');
        $candidates = "SELECT l.id, l.user_id, l.title, l.description, l.share_token, u.username, u.display_name,
            l.title AS sort_name, $published AS published_at, GREATEST(l.updated_at, $published) AS recent_at$cover";
        $where = self::PUBLIC_PROFILE . ' AND ' . self::PUBLIC_LIST;
        $values = [];
        if ($media !== '') {
            $where .= $custom
                ? ' AND EXISTS (SELECT 1 FROM list_items i
                    JOIN user_media um ON um.id = i.user_media_id AND um.user_id = l.user_id
                    JOIN media m ON m.id = um.media_id WHERE i.list_id = l.id AND m.media_type = ?)'
                : ' AND EXISTS (SELECT 1 FROM tier_list_items i LEFT JOIN media m ON m.id = i.media_id
                    WHERE i.list_id = l.id AND COALESCE(i.custom_type, m.media_type) = ?)';
            $values[] = $media;
        }
        [$window, $order, $search] = $this->window(
            $candidates, "FROM $table l JOIN users u ON u.id = l.user_id", $where,
            ['l.title', $username, 'u.display_name', 'l.description'], $query, $sort, $limit, $offset,
        );
        $count = ListShareRepository::itemCountSql($kind, 'p');
        return $this->read("SELECT p.*, ($count) AS item_count FROM ($window) p ORDER BY $order", [...$search, ...$values]);
    }

    private function window(
        string $select,
        string $from,
        string $where,
        array $fields,
        string $query,
        string $sort,
        int $limit,
        int $offset,
    ): array {
        $values = [];
        if ($query !== '') {
            $exact = array_map(static fn (string $field): string => "$field = search.term", $fields);
            $partial = array_map(static fn (string $field): string => "$field LIKE search.pattern ESCAPE '!'", $fields);
            if ($sort === 'relevance') {
                $rank = '';
                foreach ([...$exact, ...$partial] as $position => $condition) {
                    $rank .= " WHEN $condition THEN $position";
                }
                $select .= ", CASE$rank END AS relevance";
            }
            $from .= ' CROSS JOIN (SELECT CAST(? AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci AS term,
                CAST(? AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci AS pattern) search';
            $where = '(' . implode(' OR ', $partial) . ') AND ' . $where;
            $values = [$query, '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%'];
        }

        $order = match ($sort) {
            'relevance' => 'relevance ASC, published_at DESC, id DESC',
            'updated' => 'recent_at DESC, id DESC',
            'name' => 'sort_name ASC, id DESC',
            'newest' => 'published_at DESC, id DESC',
        };
        // Beperk de selectie voordat de tellingen en voorbeeldkaarten worden toegevoegd.
        // De aliassen verwijzen hier expliciet naar de selectiekolommen, ook bij namen als id en published_at.
        return ["SELECT * FROM ($select $from WHERE $where) candidates ORDER BY $order LIMIT $limit OFFSET $offset", $order, $values];
    }

    private function read(string $sql, array $values): array
    {
        $statement = $this->connection->prepare($sql);
        $statement->execute($values);
        return $statement->fetchAll();
    }
}
