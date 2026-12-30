<?php

declare(strict_types=1);

namespace MyFunList\TierLists;

use Closure;
use MyFunList\Auth\AuthenticatedUser;
use MyFunList\Http\ApiException;
use MyFunList\Infrastructure\AccountQuota;
use MyFunList\Infrastructure\Database;
use MyFunList\Infrastructure\DatabaseUnavailable;
use MyFunList\Infrastructure\MediaRepository;
use MyFunList\Infrastructure\TierListCoverDiagnostics;
use MyFunList\Infrastructure\TierListCoverQuota;
use MyFunList\Infrastructure\TierListCoverRepository;
use MyFunList\Infrastructure\TierListRepository;
use MyFunList\Infrastructure\UserMediaRepository;
use MyFunList\Provider\IgdbAccess;
use MyFunList\RateLimit\RateLimiter;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class TierListService
{
    private ?PDO $connection = null;
    private ?TierListRepository $boards = null;

    public function __construct(
        private readonly Database $database,
        private readonly ?RateLimiter $limiter = null,
        private readonly bool $customCoversEnabled = false,
    ) {
    }

    public function all(AuthenticatedUser $user, array $query): array
    {
        $cursor = TierListDraft::cursor($query);
        return $this->boards()->listForUser($user->id, $cursor);
    }

    public function create(AuthenticatedUser $user, array $body, mixed $idempotencyKey): array
    {
        $settings = TierListDraft::create($body);
        $key = TierListDraft::creationKey($idempotencyKey);
        $hash = $key === null ? null : hash('sha256', json_encode($settings, JSON_THROW_ON_ERROR));
        return $this->transaction(function () use ($user, $settings, $key, $hash): array {
            $connection = $this->connection();
            AccountQuota::lockOwner($connection, $user->id);
            $existing = $key === null ? null : $this->boards()->findCreation($user->id, $key);
            if ($existing !== null) {
                if (!hash_equals($existing['hash'], $hash)) {
                    throw new ApiException(409, 'idempotency_conflict', 'This creation key was already used for different board settings.');
                }
                return ['created' => false, 'board' => $this->snapshot($existing['board'])];
            }

            AccountQuota::requireCapacity($connection, 'boards', $user->id);
            $this->limiter?->admit(['collection_create_user' => $user->id], $connection);
            $id = $this->boards()->insert($user->id, $settings, $key, $hash);
            if ($id === null) throw new RuntimeException('Tier List creation key had no board.');
            $this->boards()->writeLanes($id, TierListDraft::defaults(), [], []);
            return ['created' => true, 'board' => $this->snapshot($this->owned($user, $id))];
        });
    }

    public function get(AuthenticatedUser $user, string $id): array
    {
        return $this->transaction(fn (): array => $this->snapshot($this->owned($user, $id)));
    }

    public function save(AuthenticatedUser $user, string $id, Closure $readBody): array
    {
        return $this->transaction(function () use ($user, $id, $readBody): array {
            $board = $this->owned($user, $id, true);
            $draft = TierListDraft::save($readBody());
            self::requireRevision($board, $draft['revision']);
            self::requireNextRevision($board);

            $lanes = $this->boards()->lanes($id);
            $this->retainRemovedTierItems($draft, $lanes);
            $items = array_filter(array_merge($draft['unranked'], ...array_column($draft['tiers'], 'items')),
                static fn (array $item): bool => $item['source'] !== TierListCustomMedia::SOURCE);
            // Bestaande plaatsingen blijven bewerkbaar als de pilot uitstaat of het Library-item is verwijderd.
            $existingIgdb = [];
            foreach ($lanes as $lane) {
                foreach ($lane['items'] as $item) {
                    if ($item['source'] === 'igdb') $existingIgdb[TierListDraft::identityKey($item)] = true;
                }
            }
            $ids = (new MediaRepository($this->connection()))->findIdsByIdentities($items);
            $newIgdb = [];
            foreach ($items as $item) {
                $key = TierListDraft::identityKey($item);
                $mediaId = $ids[$key] ?? null;
                if ($item['source'] === 'igdb' && !isset($existingIgdb[$key])) {
                    $newIgdb[] = $mediaId;
                } elseif ($mediaId === null) {
                    throw new ApiException(422, 'unknown_media', 'One or more items are unavailable in the shared catalogue.', [
                        'items' => 'Select media already present in the catalogue.',
                    ]);
                }
            }
            if ($newIgdb !== [] && (!IgdbAccess::allows($user->id) || in_array(null, $newIgdb, true)
                || !(new UserMediaRepository($this->connection()))->ownsAllForPlacement($user->id, $newIgdb))) {
                throw TierListDraft::invalid('items', 'New IGDB placements require pilot access and an item saved in your Library.');
            }

            $this->boards()->writeLanes($id, $draft['tiers'], $draft['unranked'], $ids, replace: true);
            $this->boards()->update($user->id, $id, $draft);
            $lanes = $this->boards()->lanes($id);
            (new TierListCoverRepository($this->connection()))->synchronize($id, $board['revision'] + 1, self::coverHash($lanes));
            return $this->snapshot($this->owned($user, $id), $lanes);
        });
    }

    public function saveCover(AuthenticatedUser $user, string $id, int $revision, string $png): array
    {
        return $this->coverTransaction(function (PDO $connection) use ($user, $id, $revision, $png): array {
            $boards = new TierListRepository($connection);
            $covers = new TierListCoverRepository($connection);
            AccountQuota::lockOwner($connection, $user->id);
            $board = $this->owned($user, $id, true, $boards);
            self::requireRevision($board, $revision);
            if ($board['coverMode'] === 'custom') {
                throw new ApiException(409, 'revision_conflict', 'This board already has a custom cover.');
            }
            if ($board['coverId'] !== null) {
                return ['coverId' => $board['coverId']];
            }
            $existing = $covers->storedSize($id);
            if ($existing === null) AccountQuota::requireCapacity($connection, 'covers', $user->id);
            $lanes = $boards->lanes($id);
            $sources = [];
            foreach ($lanes as $lane) {
                foreach ($lane['items'] as $item) {
                    // De herkomst van pixels in een aangeleverde PNG is niet verifieerbaar.
                    if ($item['source'] === 'igdb') {
                        throw TierListDraft::invalid('cover', 'Automatic covers are unavailable for boards with IGDB items.');
                    }
                    if ($item['artworkImage'] !== null && in_array($item['source'], ['tmdb', 'rawg'], true)) {
                        $sources[$item['source']] = true;
                    }
                }
            }
            TierListCoverQuota::requireCapacity($connection, strlen($png) - ($existing['bytes'] ?? 0), 0);
            return ['coverId' => $covers->store($id, 'automatic', $revision, self::coverHash($lanes),
                array_keys($sources), $png, $existing !== null)];
        });
    }

    public function updateCustomCover(AuthenticatedUser $user, string $id, int $revision, ?string $png): array
    {
        if ($png !== null) {
            return $this->coverTransaction(function (PDO $connection) use ($user, $id, $revision, $png): array {
                $boards = new TierListRepository($connection);
                $covers = new TierListCoverRepository($connection);
                AccountQuota::lockOwner($connection, $user->id);
                $board = $this->owned($user, $id, true, $boards);
                self::requireRevision($board, $revision);
                self::requireNextRevision($board);
                $existing = $covers->storedSize($id);
                if ($existing === null) AccountQuota::requireCapacity($connection, 'covers', $user->id, customCover: true);
                $replacingCustom = ($existing['mode'] ?? null) === 'custom';
                $bytes = strlen($png);
                $customDelta = $bytes - ($replacingCustom ? $existing['bytes'] : 0);
                AccountQuota::requireCustomCoverCapacity($connection, $user->id, (int) !$replacingCustom, $customDelta);
                TierListCoverQuota::requireCapacity($connection, $bytes - ($existing['bytes'] ?? 0), $customDelta);
                // De lagere revisie houdt de privécover weg uit lezers van vóór deze functie.
                $coverId = $covers->store($id, 'custom', $revision, hash('sha256', $png, true), [], $png, $existing !== null);
                $boards->advanceCoverRevision($user->id, $id);
                return ['revision' => $revision + 1, 'coverMode' => 'custom', 'coverId' => $coverId];
            });
        }

        return $this->transaction(function () use ($user, $id, $revision): array {
            $board = $this->owned($user, $id, true);
            self::requireRevision($board, $revision);
            if ($board['coverMode'] !== 'custom') {
                return ['revision' => $revision, 'coverMode' => 'automatic', 'coverId' => $board['coverId']];
            }
            (new TierListCoverRepository($this->connection()))->removeCustom($id);
            // Ook bij een uitgeputte revisie blijft verwijderen mogelijk; het bord kan dan niet meer wijzigen.
            if ($revision < TierListDraft::MAX_REVISION) {
                $this->boards()->advanceCoverRevision($user->id, $id);
                $revision++;
            }
            return ['revision' => $revision, 'coverMode' => 'automatic', 'coverId' => null];
        });
    }

    public function delete(AuthenticatedUser $user, string $id, Closure $readBody): void
    {
        $this->transaction(function () use ($user, $id, $readBody): void {
            $board = $this->owned($user, $id, true);
            self::requireRevision($board, TierListDraft::deleteRevision($readBody()));
            $this->boards()->delete($user->id, $id);
        });
    }

    private function retainRemovedTierItems(array &$draft, array $oldLanes): void
    {
        $remainingTiers = array_column($draft['tiers'], null, 'key');
        $remainingTiers[TierListDraft::UNRANKED] = true;
        $placed = [];
        foreach (array_merge($draft['unranked'], ...array_column($draft['tiers'], 'items')) as $item) {
            $placed[TierListDraft::identityKey($item)] = true;
        }
        $removed = [];
        foreach ($draft['removedItems'] as $item) {
            $removed[TierListDraft::identityKey($item)] = true;
        }

        foreach (array_diff_key($oldLanes, $remainingTiers) as $lane) {
            foreach ($lane['items'] as $item) {
                $key = TierListDraft::identityKey($item);
                if (isset($placed[$key])) {
                    continue;
                }
                if (isset($removed[$key])) {
                    unset($removed[$key]);
                    continue;
                }
                if (!in_array($item['mediaType'], $draft['allowedTypes'], true) || count($placed) >= TierListDraft::MAX_ITEMS) {
                    throw TierListDraft::invalid('items', 'Place or explicitly remove items from deleted tiers within the board limits.');
                }
                $draft['unranked'][] = $item;
                $placed[$key] = true;
            }
        }
        if ($removed !== []) {
            throw TierListDraft::invalid('removedItems', 'Only unplaced items from deleted tiers may be explicitly removed.');
        }
    }

    private static function requireRevision(array $board, int $expected): void
    {
        if ($board['revision'] !== $expected) {
            throw new ApiException(409, 'revision_conflict', 'This board changed. Reload it before saving or deleting.');
        }
    }

    private static function requireNextRevision(array $board): void
    {
        if ($board['revision'] === TierListDraft::MAX_REVISION) {
            throw new ApiException(409, 'revision_exhausted', 'This board has reached its revision limit.');
        }
    }

    private static function coverHash(array $lanes): string
    {
        return hash('sha256', json_encode($lanes, JSON_THROW_ON_ERROR), true);
    }

    private function snapshot(array $board, ?array $lanes = null): array
    {
        $lanes ??= $this->boards()->lanes($board['id']);
        if (!isset($lanes[TierListDraft::UNRANKED]) || count($lanes) < 2) {
            throw new RuntimeException('Tier List lanes are incomplete.');
        }
        $unranked = $lanes[TierListDraft::UNRANKED]['items'];
        unset($lanes[TierListDraft::UNRANKED]);
        return $board + ['tiers' => array_values($lanes), 'unranked' => $unranked]
            + ($this->customCoversEnabled ? ['customCoversEnabled' => true] : []);
    }

    private function owned(AuthenticatedUser $user, string $id, bool $write = false, ?TierListRepository $boards = null): array
    {
        return ($boards ?? $this->boards())->findForUser($user->id, $id, $write)
            ?? throw new ApiException(404, 'tier_list_not_found', 'Tier list not found.');
    }

    private function transaction(Closure $operation): mixed
    {
        return self::inTransaction($this->connection(), $operation);
    }

    private function coverTransaction(Closure $operation): array
    {
        try {
            // Gebruik een eigen verbinding zodat time-outs en isolatie niet op andere bewerkingen doorwerken.
            $connection = $this->database->connect(2);
            $connection->exec('SET SESSION innodb_lock_wait_timeout = 2, lock_wait_timeout = 2');
            $connection->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            return self::inTransaction($connection, fn () => $operation($connection));
        } catch (PDOException|DatabaseUnavailable $error) {
            $event = $error instanceof PDOException && (int) ($error->errorInfo[1] ?? 0) === 1665
                ? TierListCoverDiagnostics::BINLOG
                : TierListCoverDiagnostics::STORAGE;
            throw TierListCoverQuota::unavailable($event);
        }
    }

    private static function inTransaction(PDO $connection, Closure $operation): mixed
    {
        $connection->beginTransaction();
        try {
            $result = $operation();
            $connection->commit();
            return $result;
        } catch (Throwable $exception) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $exception;
        }
    }

    private function connection(): PDO
    {
        return $this->connection ??= $this->database->connect();
    }

    private function boards(): TierListRepository
    {
        return $this->boards ??= new TierListRepository($this->connection());
    }
}
