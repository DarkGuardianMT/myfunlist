<?php

declare(strict_types=1);

namespace MyFunList\Lists;

use Closure;
use MyFunList\Auth\AuthenticatedUser;
use MyFunList\Domain\IgdbPresentation;
use MyFunList\Http\ApiException;
use MyFunList\Infrastructure\Database;
use MyFunList\Infrastructure\ListShareRepository;
use MyFunList\Infrastructure\TierListRepository;
use MyFunList\Infrastructure\UserMediaRepository;
use MyFunList\TierLists\TierListDraft;
use MyFunList\TierLists\TierListMedia;
use PDO;
use Throwable;

final class ListSharingService
{
    private const VISIBILITIES = ['private', 'unlisted', 'public'];

    public function __construct(private readonly Database $database)
    {
    }

    public function settings(AuthenticatedUser $user, string $kind, string $id): array
    {
        $repository = new ListShareRepository($this->database->connect());
        return self::settingsPayload($this->owned($repository, $kind, $id, $user));
    }

    public function update(AuthenticatedUser $user, string $kind, string $id, Closure $readBody): array
    {
        return $this->transaction(function (PDO $connection) use ($user, $kind, $id, $readBody): array {
            $repository = new ListShareRepository($connection);
            $current = $this->owned($repository, $kind, $id, $user, true);
            $input = $readBody();
            $visibility = $input['visibility'] ?? null;
            $replace = array_key_exists('replaceLink', $input) ? $input['replaceLink'] : false;
            if (array_diff(array_keys($input), ['visibility', 'replaceLink']) !== []
                || !in_array($visibility, self::VISIBILITIES, true) || !is_bool($replace)
                || ($replace && ($visibility === 'private' || $visibility !== $current['visibility']))) {
                throw new ApiException(422, 'validation_error', 'Choose a valid sharing setting.');
            }
            if ($visibility === $current['visibility'] && !$replace) {
                return self::settingsPayload($current);
            }

            $token = $visibility === 'private' ? null : bin2hex(random_bytes(32));
            $repository->write($kind, $id, $user->id, $visibility, $token);
            return ['visibility' => $visibility, 'shareToken' => $token];
        });
    }

    public function shared(string $kind, mixed $token): array
    {
        if (!self::validToken($token)) {
            throw self::missing();
        }
        return $this->transaction(function (PDO $connection) use ($kind, $token): array {
            $row = (new ListShareRepository($connection))->byToken($kind, $token);
            if ($row === false) throw self::missing();
            $list = ['visibility' => $row['visibility'], 'title' => $row['title'], 'description' => $row['description']];
            if ($kind === 'lists') {
                $items = (new UserMediaRepository($connection))->listForCustomList((string) $row['user_id'], (string) $row['id']);
                return $list + ['items' => array_map(static fn (array $item): array => self::card($item['media']), $items)];
            }

            $lanes = (new TierListRepository($connection))->lanes((string) $row['id']);
            $unranked = $lanes[TierListDraft::UNRANKED]['items'];
            unset($lanes[TierListDraft::UNRANKED]);
            $tiers = array_map(static fn (array $lane): array => [
                'name' => $lane['name'], 'color' => $lane['color'], 'items' => array_map(self::card(...), $lane['items']),
            ], array_values($lanes));
            return $list + ['coverId' => $row['cover_id'], 'tiers' => $tiers, 'unranked' => array_map(self::card(...), $unranked)];
        });
    }

    public static function validToken(mixed $token): bool
    {
        return is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token) === 1;
    }

    private static function card(array $media): array
    {
        if ($media['source'] === 'igdb') {
            $identity = ['mediaType' => 'game', 'source' => 'igdb'];
            if (!IgdbPresentation::publicDisplay()) return $identity + ['title' => 'Game', 'artworkImage' => null];
            return $identity + [
                'title' => $media['title'],
                'artworkImage' => IgdbPresentation::cover($media['coverImage'] ?? $media['artworkImage'] ?? null),
            ] + array_intersect_key($media, ['gameType' => true, 'versionTitle' => true]);
        }
        $card = [
            'title' => $media['title'], 'mediaType' => $media['mediaType'], 'source' => $media['source'],
            'artworkImage' => TierListMedia::safeImage($media['coverImage'] ?? null)
                ?? TierListMedia::safeImage($media['posterImage'] ?? null)
                ?? TierListMedia::safeImage($media['artworkImage'] ?? null),
        ];
        if ($media['source'] === 'custom') $card['year'] = $media['year'];
        return $card;
    }

    private function owned(ListShareRepository $repository, string $kind, string $id, AuthenticatedUser $user, bool $lock = false): array
    {
        $row = $repository->forOwner($kind, $id, $user->id, $lock);
        if ($row === false) throw self::missing();
        return $row;
    }

    private static function settingsPayload(array $row): array
    {
        return ['visibility' => $row['visibility'], 'shareToken' => $row['share_token']];
    }

    private static function missing(): ApiException
    {
        return new ApiException(404, 'list_not_found', 'List not found.');
    }

    private function transaction(Closure $operation): array
    {
        $connection = $this->database->connect();
        $connection->beginTransaction();
        try {
            $result = $operation($connection);
            $connection->commit();
            return $result;
        } catch (Throwable $error) {
            if ($connection->inTransaction()) $connection->rollBack();
            throw $error;
        }
    }
}
