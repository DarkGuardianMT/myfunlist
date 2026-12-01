<?php

declare(strict_types=1);

namespace MyFunList\Community;

use MyFunList\Http\ApiException;
use MyFunList\Infrastructure\CommunityRepository;
use MyFunList\Infrastructure\Database;
use MyFunList\Infrastructure\ListShareRepository;
use MyFunList\Lists\PublicListPreview;
use Throwable;

final class CommunityService
{
    private const PAGE_SIZE = 12;
    private const MAX_PAGE = 10000;

    public function __construct(
        private readonly Database $database,
        private readonly bool $tierListsEnabled,
    ) {
    }

    public function browse(array $parameters): array
    {
        $kind = $parameters['kind'] ?? 'lists';
        $query = $parameters['q'] ?? '';
        $media = $parameters['media'] ?? '';
        $page = $parameters['page'] ?? '1';
        $query = is_string($query) ? preg_replace('/^\s+|\s+$/u', '', $query) : null;
        $sort = $parameters['sort'] ?? ($query === '' ? 'newest' : 'relevance');
        if (array_diff(array_keys($parameters), ['kind', 'q', 'media', 'sort', 'page']) !== []
            || !in_array($kind, ['lists', 'tier-lists', 'people'], true)
            || $query === null || preg_match('/^[^\p{Cc}]{0,120}$/uD', $query) !== 1
            || !in_array($media, ['', 'book', 'movie', 'tv', 'game'], true) || ($kind === 'people' && $media !== '')
            || !in_array($sort, ['newest', 'updated', 'name', 'relevance'], true) || ($sort === 'relevance' && $query === '')
            || !is_string($page) || preg_match('/^[1-9][0-9]{0,4}$/D', $page) !== 1 || (int) $page > self::MAX_PAGE) {
            throw new ApiException(422, 'validation_error', 'Choose a valid Community search, filter, sort and page.');
        }
        if ($kind === 'tier-lists' && !$this->tierListsEnabled) {
            throw new ApiException(404, 'community_kind_unavailable', 'This Community section is unavailable.');
        }

        $page = (int) $page;
        $offset = ($page - 1) * self::PAGE_SIZE;
        $limit = self::PAGE_SIZE + 1;
        $connection = $this->database->connect();
        $repository = new CommunityRepository($connection);
        // Deelkaartgegevens en hun actuele zichtbaarheid horen bij dezelfde leesmomentopname.
        $connection->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        $connection->beginTransaction();
        try {
            $rows = $kind === 'people'
                ? $repository->people($query, $sort, $limit, $offset, $this->tierListsEnabled)
                : $repository->lists($kind, $query, $media, $sort, $limit, $offset);
            $hasMore = count($rows) > self::PAGE_SIZE;
            if ($hasMore) array_pop($rows);
            if ($kind === 'people') {
                $items = array_map(static fn (array $row): array => [
                    'username' => $row['username'],
                    'displayName' => $row['display_name'],
                    'biography' => PublicListPreview::excerpt($row['biography']),
                    'avatarUrl' => $row['avatar_url'],
                    'counts' => ['lists' => (int) $row['custom_count']]
                        + (isset($row['tier_count']) ? ['tier-lists' => (int) $row['tier_count']] : []),
                ], $rows);
            } else {
                $items = PublicListPreview::cards(new ListShareRepository($connection), $kind, $rows);
                foreach ($rows as $index => $row) {
                    $items[$index]['owner'] = ['username' => $row['username'], 'displayName' => $row['display_name']];
                }
            }
            $connection->commit();
            return [
                'items' => $items,
                'nextPage' => $hasMore && $page < self::MAX_PAGE ? $page + 1 : null,
                'tierListsEnabled' => $this->tierListsEnabled,
            ];
        } catch (Throwable $error) {
            if ($connection->inTransaction()) $connection->rollBack();
            throw $error;
        }
    }
}
