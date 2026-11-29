<?php

declare(strict_types=1);

namespace MyFunList\TierLists;

final class TierListCustomMedia
{
    public const SOURCE = 'custom';

    public static function parse(array $input, bool $identityOnly): array
    {
        $type = $input['mediaType'] ?? null;
        $id = $input['sourceId'] ?? null;
        $fields = ['source', 'mediaType', 'sourceId'];
        if (!$identityOnly) {
            $fields = [...$fields, 'title', 'year', 'artworkImage'];
        }
        if (array_diff(array_keys($input), $fields) !== [] || !is_string($id)
            || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $id) !== 1) {
            throw TierListDraft::invalid('items', 'Supply a valid custom media identity and only the supported fields.');
        }
        if (!in_array($type, TierListDraft::TYPES, true)) {
            throw TierListDraft::invalid('mediaType', 'Select a supported media type.');
        }
        $identity = ['source' => self::SOURCE, 'mediaType' => $type, 'sourceId' => $id];
        if ($identityOnly) {
            return $identity;
        }

        $title = TierListDraft::text($input['title'] ?? null, 200, 'title');
        $year = $input['year'] ?? null;
        if ($year !== null && (!is_int($year) || $year < 1 || $year > 9999)) {
            throw TierListDraft::invalid('year', 'Enter a whole year from 1 to 9999.');
        }
        $image = $input['artworkImage'] ?? null;
        if ($image !== null && self::safeImage($image) === null) {
            throw TierListDraft::invalid('artworkImage', 'Enter an HTTPS image URL on a public hostname.');
        }
        return $identity + ['title' => $title, 'year' => $year, 'artworkImage' => $image];
    }

    public static function safeImage(mixed $image): ?string
    {
        if (!is_string($image) || strlen($image) > 2048
            || preg_match('~[^\x21-\x7e]|[\\\\<>"`]|%(?![0-9a-f]{2})~i', $image) !== 0
            || preg_match('~^https://([^/?#]+)~i', $image, $parts) !== 1) {
            return null;
        }
        $authority = $parts[1];
        $host = str_ends_with($authority, ':443') ? substr($authority, 0, -4) : $authority;
        // Alleen DNS-hostnamen toelaten; de server maakt geen verbinding met de URL.
        return preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/iD', $host) === 1
            && strlen($host) <= 253
            && preg_match('/(?:^|\.)(?:localhost|local|internal|lan|home|onion)$/iD', $host) === 0 ? $image : null;
    }

    public static function card(array $row): array
    {
        return [
            'source' => self::SOURCE, 'mediaType' => $row['custom_type'], 'sourceId' => $row['custom_id'],
            'title' => $row['custom_title'], 'year' => $row['custom_year'] === null ? null : (int) $row['custom_year'],
            'artworkImage' => self::safeImage($row['custom_artwork']),
        ];
    }
}
