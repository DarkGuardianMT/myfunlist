<?php

declare(strict_types=1);

namespace MyFunList\Infrastructure;

use InvalidArgumentException;
use JsonException;
use MyFunList\Domain\IgdbPresentation;
use MyFunList\Domain\MediaRules;
use PDO;
use stdClass;
use UnexpectedValueException;

final class MediaRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function create(
        string $source,
        string $mediaType,
        string $sourceId,
        string $title,
        array $metadata,
    ): string {
        if (array_is_list($metadata) && $metadata !== []) {
            throw new InvalidArgumentException('Metadata must be an object.');
        }

        $statement = $this->connection->prepare(<<<'SQL'
INSERT INTO media (source, media_type, source_id, title, metadata)
VALUES (:source, :media_type, :source_id, :title, :metadata)
SQL);
        $statement->execute([
            'source' => $source,
            'media_type' => $mediaType,
            'source_id' => $sourceId,
            'title' => $title,
            'metadata' => json_encode((object) $metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        return $this->connection->lastInsertId();
    }

    public function findById(string $id): ?array
    {
        $statement = $this->connection->prepare(<<<'SQL'
SELECT id, source, media_type, source_id, title, metadata, created_at, updated_at
FROM media WHERE id = :id
SQL);
        $statement->execute(['id' => $id]);
        return $this->hydrate($statement->fetch());
    }

    public function findByIdentity(string $source, string $mediaType, string $sourceId, bool $lock = false): ?array
    {
        $lockSql = $lock ? 'FOR UPDATE' : '';
        $statement = $this->connection->prepare(<<<SQL
SELECT id, source, media_type, source_id, title, metadata, created_at, updated_at
FROM media WHERE source = :source AND media_type = :media_type AND source_id = :source_id
{$lockSql}
SQL);
        $statement->execute([
            'source' => $source,
            'media_type' => $mediaType,
            'source_id' => $sourceId,
        ]);

        return $this->hydrate($statement->fetch());
    }

    public function findOwnedIgdb(string $userId, string $sourceId): ?array
    {
        if (!MediaRules::isValidSourceId('igdb', $sourceId)) return null;
        $statement = $this->connection->prepare(<<<'SQL'
SELECT m.id, m.source, m.media_type, m.source_id, m.title, m.metadata
FROM media m
WHERE m.source = 'igdb' AND m.media_type = 'game' AND m.source_id = ?
  AND (EXISTS (SELECT 1 FROM user_media u WHERE u.media_id = m.id AND u.user_id = ?)
    OR EXISTS (SELECT 1 FROM tier_list_items i JOIN tier_lists l ON l.id = i.list_id
               WHERE i.media_id = m.id AND l.user_id = ?))
SQL);
        $statement->execute([$sourceId, $userId, $userId]);
        $row = $this->hydrate($statement->fetch());
        if ($row === null || $row['source'] !== 'igdb' || $row['media_type'] !== 'game' || $row['source_id'] !== $sourceId) {
            return null;
        }
        return ['source' => 'igdb', 'mediaType' => 'game', 'sourceId' => $sourceId, 'title' => $row['title']]
            + IgdbPresentation::metadata($row['metadata']);
    }

    public function findIdsByIdentities(array $identities): array
    {
        if ($identities === []) {
            return [];
        }
        $tuples = implode(', ', array_fill(0, count($identities), '(?, ?, ?)'));
        $values = [];
        foreach ($identities as $identity) {
            array_push($values, $identity['source'], $identity['mediaType'], $identity['sourceId']);
        }
        $statement = $this->connection->prepare(
            'SELECT id, source, media_type, source_id FROM media WHERE (source, media_type, source_id) IN (' . $tuples . ')',
        );
        $statement->execute($values);

        $ids = [];
        foreach ($statement->fetchAll() as $row) {
            $ids[implode(':', [$row['source'], $row['media_type'], $row['source_id']])] = (string) $row['id'];
        }
        return $ids;
    }

    private function hydrate(array|false $row): ?array
    {
        if ($row === false) {
            return null;
        }

        try {
            $metadata = json_decode($row['metadata'], false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new UnexpectedValueException('Stored media metadata is invalid.', previous: $exception);
        }

        if (!$metadata instanceof stdClass) {
            throw new UnexpectedValueException('Stored media metadata must be an object.');
        }

        $row['id'] = (string) $row['id'];
        $row['metadata'] = get_object_vars($metadata);

        return $row;
    }
}
