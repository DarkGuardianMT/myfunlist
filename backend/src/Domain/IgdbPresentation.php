<?php

declare(strict_types=1);

namespace MyFunList\Domain;

final class IgdbPresentation
{
    public static function enabled(): bool
    {
        return ($_ENV['IGDB_ENABLED'] ?? $_SERVER['IGDB_ENABLED'] ?? getenv('IGDB_ENABLED')) === 'true';
    }

    public static function publicDisplay(): bool
    {
        $key = 'IGDB_PUBLIC_DISPLAY_ENABLED';
        return self::enabled() && ($_ENV[$key] ?? $_SERVER[$key] ?? getenv($key)) === 'true';
    }

    public static function cover(mixed $url): ?string
    {
        return self::enabled() && is_string($url)
            && preg_match('~^https://images\.igdb\.com/igdb/image/upload/t_cover_big/[A-Za-z0-9_-]{1,128}\.jpg$~D', $url) === 1
            ? $url : null;
    }

    // Alleen bekende samenvattingsvelden uit opgeslagen catalogusgegevens doorgeven.
    public static function metadata(array $metadata): array
    {
        $result = [];
        $cover = self::cover($metadata['coverImage'] ?? $metadata['artworkImage'] ?? null);
        if ($cover !== null) $result['coverImage'] = $cover;
        foreach (['gameType' => 256, 'versionTitle' => 512, 'parentGameTitle' => 512, 'versionParentTitle' => 512] as $name => $max) {
            $value = $metadata[$name] ?? null;
            if (is_string($value) && trim($value) !== '' && preg_match('/^[^\p{Cc}]{1,' . $max . '}$/uD', $value) === 1) {
                $result[$name] = $value;
            }
        }
        foreach (['parentGameId', 'versionParentId'] as $name) {
            $value = $metadata[$name] ?? null;
            if (is_string($value) && MediaRules::isValidSourceId('igdb', $value)) $result[$name] = $value;
        }
        foreach (['platforms', 'genres', 'developers', 'publishers'] as $name) {
            $values = $metadata[$name] ?? null;
            if (!is_array($values) || !array_is_list($values) || !$values || count($values) > 32) continue;
            foreach ($values as $value) {
                if (!is_string($value) || trim($value) === '' || preg_match('/^[^\p{Cc}]{1,256}$/uD', $value) !== 1) {
                    continue 2;
                }
            }
            $result[$name] = $values;
        }
        $date = $metadata['releaseDate'] ?? null;
        if (is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            $result['releaseDate'] = $date;
            $result['releaseYear'] = $parts[1];
        } elseif (is_string($metadata['releaseYear'] ?? null) && preg_match('/^[1-9]\d{3}$/D', $metadata['releaseYear']) === 1) {
            $result['releaseYear'] = $metadata['releaseYear'];
        }
        return $result;
    }
}
