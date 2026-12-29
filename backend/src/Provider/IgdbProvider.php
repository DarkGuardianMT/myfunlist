<?php

declare(strict_types=1);

namespace MyFunList\Provider;

use MyFunList\Domain\MediaRules;

final class IgdbProvider implements MediaSearcher, MediaResolver, MediaDetailResolver
{
    private const FIELDS = 'fields id,name,first_release_date,platforms.name,genres.name,game_type.type,'
        . 'cover.image_id,parent_game.id,parent_game.name,version_parent.id,version_parent.name,version_title';

    public function __construct(private readonly IgdbClient $client)
    {
    }

    public static function fromEnvironment(IgdbTransport $transport): self
    {
        return new self(new IgdbClient($transport, self::setting('IGDB_STATE_DIRECTORY'),
            self::setting('APP_ENV'), self::setting('IGDB_CLIENT_ID'), self::setting('IGDB_CLIENT_SECRET')));
    }

    public function search(string $mediaType, string $query): array
    {
        if ($mediaType !== 'game' || !preg_match('/^[^\p{Cc}]{1,200}$/uD', $query) || trim($query) === '') {
            throw self::invalid();
        }
        // APICalypse hoeft JSON-escapes niet te herkennen. Houd de aanhalingstekens vast en scheid zoektermen met spaties.
        $terms = trim(preg_replace('/\p{Z}+/u', ' ', str_replace(['"', '\\'], ' ', $query)) ?? '');
        if ($terms === '') return [];

        $rows = $this->client->games(self::FIELDS . '; search "' . $terms . '"; limit 20;');
        if (!array_is_list($rows) || count($rows) > 20) throw self::invalid();
        $games = [];
        foreach ($rows as $row) {
            $game = self::summary($row);
            // De volgorde en alle afzonderlijke uitvoeringen van dezelfde titel blijven behouden.
            $games[$game['sourceId']] ??= $game;
        }
        return array_values($games);
    }

    public function resolve(string $source, string $mediaType, string $sourceId): array
    {
        $row = $this->exactRow($source, $mediaType, $sourceId, self::FIELDS, retryUnauthorized: false);
        return self::summary($row);
    }

    public function resolveDetail(string $source, string $mediaType, string $sourceId): array
    {
        $row = $this->exactRow($source, $mediaType, $sourceId, self::FIELDS . ',summary,involved_companies.company.name,'
            . 'involved_companies.developer,involved_companies.publisher', retryUnauthorized: true);
        $game = self::summary($row, true);

        foreach (self::entries($row['involved_companies'] ?? []) as $company) {
            foreach (['developer', 'publisher'] as $role) {
                if (!is_bool($company[$role] ?? false)) throw self::invalid();
                if ($company[$role] ?? false) {
                    $name = self::text($company['company']['name'] ?? null);
                    $game[$role . 's'][$name] = $name;
                }
            }
        }
        foreach (['developers', 'publishers'] as $key) {
            if (isset($game[$key])) $game[$key] = array_slice(array_values($game[$key]), 0, 32);
        }

        $detail = self::detail($game);
        if (isset($row['summary'])) {
            if (!is_string($row['summary'])) throw self::invalid();
            $plain = trim(strip_tags($row['summary']));
            if ($plain !== '' && preg_match('/^.{1,20000}/us', $plain, $match)) $detail['description'] = $match[0];
        }
        return $detail;
    }

    private function exactRow(string $source, string $mediaType, string $sourceId, string $fields, bool $retryUnauthorized): array
    {
        if ($source !== 'igdb' || $mediaType !== 'game' || !MediaRules::isValidSourceId($source, $sourceId)) {
            throw self::missing();
        }
        $rows = $this->client->games($fields . '; where id = ' . $sourceId . '; limit 1;', $retryUnauthorized);
        if ($rows === []) throw self::missing();
        if (!array_is_list($rows) || count($rows) !== 1 || !is_array($rows[0]) || self::id($rows[0]['id'] ?? null) !== $sourceId) {
            throw self::invalid();
        }
        return $rows[0];
    }

    public static function detail(array $game): array
    {
        $fields = ['releaseDate', 'platforms', 'developers', 'publishers', 'gameType', 'versionTitle',
            'parentGameId', 'parentGameTitle', 'versionParentId', 'versionParentTitle'];
        $details = array_filter(array_intersect_key($game, array_flip($fields)),
            static fn ($value) => $value !== null && $value !== []);
        $result = ['source' => 'igdb', 'mediaType' => 'game', 'sourceId' => $game['sourceId'],
            'title' => $game['title'], 'details' => (object) $details];
        if (isset($game['coverImage'])) $result['artworkImage'] = $game['coverImage'];
        if (!empty($game['genres'])) $result['genres'] = $game['genres'];
        return $result;
    }

    private static function summary(mixed $row, bool $largeCover = false): array
    {
        if (!is_array($row)) throw self::invalid();
        $timestamp = $row['first_release_date'] ?? null;
        if ($timestamp !== null && (!is_int($timestamp) || $timestamp < -2208988800 || $timestamp > 253402300799)) {
            throw self::invalid();
        }
        $image = $row['cover']['image_id'] ?? null;
        if (isset($row['cover']) && (!is_string($image) || !preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $image))) {
            throw self::invalid();
        }
        $size = $largeCover ? 't_cover_big_2x' : 't_cover_big';
        $game = [
            'source' => 'igdb', 'mediaType' => 'game', 'sourceId' => self::id($row['id'] ?? null),
            'title' => self::text($row['name'] ?? null, 512),
            'releaseDate' => $timestamp === null ? null : gmdate('Y-m-d', $timestamp),
            'releaseYear' => $timestamp === null ? null : gmdate('Y', $timestamp),
            'coverImage' => $image === null ? null : "https://images.igdb.com/igdb/image/upload/$size/$image.jpg",
        ];
        foreach (['platforms', 'genres'] as $field) {
            $names = [];
            foreach (self::entries($row[$field] ?? []) as $item) {
                $name = self::text($item['name'] ?? null);
                $names[$name] = $name;
            }
            $game[$field] = array_slice(array_values($names), 0, 32);
        }
        if (isset($row['game_type'])) $game['gameType'] = self::text($row['game_type']['type'] ?? null);
        if (isset($row['version_title'])) $game['versionTitle'] = self::text($row['version_title'], 512);
        foreach (['parent_game' => 'parentGame', 'version_parent' => 'versionParent'] as $key => $prefix) {
            if (!isset($row[$key])) continue;
            $game[$prefix . 'Id'] = self::id($row[$key]['id'] ?? null);
            if (isset($row[$key]['name'])) $game[$prefix . 'Title'] = self::text($row[$key]['name'], 512);
        }
        return $game;
    }

    private static function entries(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > 512) throw self::invalid();
        foreach ($value as $item) {
            if (!is_array($item) || array_is_list($item)) throw self::invalid();
        }
        return $value;
    }

    private static function text(mixed $value, int $max = 256): string
    {
        if (!is_string($value) || trim($value) === '' || !preg_match('/^[^\p{Cc}]{1,' . $max . '}$/uD', $value)) {
            throw self::invalid();
        }
        return trim($value);
    }

    private static function id(mixed $value): string
    {
        if (!is_int($value) || !MediaRules::isValidSourceId('igdb', (string) $value)) throw self::invalid();
        return (string) $value;
    }

    private static function invalid(): ProviderException
    {
        return new ProviderException(502, 'provider_error', 'Media provider returned invalid data.');
    }

    private static function missing(): ProviderException
    {
        return new ProviderException(404, 'media_not_found', 'Media was not found.');
    }

    private static function setting(string $key): string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        return is_string($value) ? $value : '';
    }
}
