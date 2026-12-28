<?php

declare(strict_types=1);

namespace MyFunList\Lists;

use MyFunList\Domain\IgdbPresentation;
use MyFunList\Infrastructure\ListShareRepository;
use MyFunList\Infrastructure\TierListCoverRepository;
use MyFunList\TierLists\TierListMedia;

final class PublicListPreview
{
    public static function cards(ListShareRepository $repository, string $kind, array $rows): array
    {
        if ($rows === []) return [];

        $ids = array_column($rows, 'id');
        $artwork = [];
        foreach ($repository->publicArtwork($kind, $ids) as $row) {
            if ($row['source'] === 'igdb' && !IgdbPresentation::publicDisplay()) continue;
            $metadata = json_decode($row['metadata'] ?? '{}', true);
            $image = $row['source'] === 'igdb'
                ? IgdbPresentation::cover($metadata['coverImage'] ?? $metadata['artworkImage'] ?? null)
                : TierListMedia::safeImage($row['custom_artwork'])
                    ?? TierListMedia::safeImage($metadata['coverImage'] ?? null)
                    ?? TierListMedia::safeImage($metadata['posterImage'] ?? null)
                    ?? TierListMedia::safeImage($metadata['artworkImage'] ?? null);
            if ($image !== null) {
                $artwork[$row['list_id']][] = [
                    'artworkImage' => $image,
                    'mediaType' => $row['media_type'] ?? $row['custom_type'],
                    'title' => $row['title'] ?? $row['custom_title'],
                    'source' => $row['source'] ?? 'custom',
                ];
            }
        }
        $colors = [];
        if ($kind === 'tier-lists') {
            foreach ($repository->publicTierColors($ids) as $row) {
                $colors[$row['list_id']][] = $row['color'];
            }
        }

        return array_map(static fn (array $row): array => [
            'title' => $row['title'],
            'description' => self::excerpt($row['description']),
            'itemCount' => (int) $row['item_count'],
            'shareToken' => $row['share_token'],
            'artwork' => $artwork[$row['id']] ?? [],
            'tierColors' => $colors[$row['id']] ?? [],
        ] + ($kind === 'tier-lists' ? TierListCoverRepository::reference($row) : []), $rows);
    }

    public static function excerpt(?string $text): ?string
    {
        return $text === null ? null : preg_replace('/^(.{180}).+$/us', '$1…', $text);
    }
}
