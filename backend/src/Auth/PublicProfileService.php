<?php

declare(strict_types=1);

namespace MyFunList\Auth;

use MyFunList\Http\ApiException;
use MyFunList\Infrastructure\Database;
use MyFunList\Infrastructure\ListShareRepository;
use MyFunList\TierLists\TierListDraft;
use MyFunList\Lists\PublicListPreview;
use Throwable;

final class PublicProfileService
{
    private const PAGE_SIZE = 12;

    public function __construct(
        private readonly Database $database,
        private readonly bool $tierListsEnabled,
    ) {
    }

    public function show(string $username, array $query): array
    {
        $name = ProfileRules::username($username) ?? throw self::missing();
        return $this->read('username', $name, $query);
    }

    public function preview(AuthenticatedUser $identity, array $query): array
    {
        return $this->read('id', $identity->id, $query);
    }

    private function read(string $field, string $value, array $query): array
    {
        $connection = $this->database->connect();
        // Identiteit, tellingen, kaartgegevens en tokens komen uit dezelfde momentopname.
        $connection->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        $connection->beginTransaction();
        try {
            $where = $field === 'id' ? 'id = ?' : "username = ? AND profile_visibility = 'public'";
            $statement = $connection->prepare("SELECT id, username, display_name, biography, avatar_url FROM users WHERE $where");
            $statement->execute([$value]);
            $row = $statement->fetch();
            if ($row === false) throw self::missing();

            $kind = $query['kind'] ?? 'lists';
            $after = $query['after'] ?? null;
            if (!in_array($kind, ['lists', 'tier-lists'], true) || ($after !== null && !TierListDraft::validId($after))) {
                throw new ApiException(422, 'validation_error', 'Choose a valid list type and page.');
            }
            $repository = new ListShareRepository($connection);
            $id = (string) $row['id'];
            $result = [
                'profile' => [
                    'username' => $row['username'],
                    'displayName' => $row['display_name'],
                    'biography' => $row['biography'],
                    'avatarUrl' => $row['avatar_url'],
                ],
                'counts' => [
                    'lists' => $repository->countPublic('lists', $id),
                    'tier-lists' => $this->tierListsEnabled ? $repository->countPublic('tier-lists', $id) : 0,
                ],
                'tierListsEnabled' => $this->tierListsEnabled,
            ];
            $result += $kind === 'tier-lists' && !$this->tierListsEnabled
                ? ['items' => [], 'nextCursor' => null] : $this->page($repository, $kind, $id, $after);
            $connection->commit();
            return $result;
        } catch (Throwable $error) {
            if ($connection->inTransaction()) $connection->rollBack();
            throw $error;
        }
    }

    private function page(ListShareRepository $repository, string $kind, string $userId, ?string $after): array
    {
        $rows = $repository->publicPage($kind, $userId, $after, self::PAGE_SIZE + 1);
        $hasMore = count($rows) > self::PAGE_SIZE;
        if ($hasMore) array_pop($rows);

        return [
            'items' => PublicListPreview::cards($repository, $kind, $rows),
            'nextCursor' => $hasMore ? (string) end($rows)['id'] : null,
        ];
    }

    private static function missing(): ApiException
    {
        return new ApiException(404, 'profile_not_found', 'Profile not found.');
    }
}
