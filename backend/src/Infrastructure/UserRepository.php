<?php

declare(strict_types=1);

namespace MyFunList\Infrastructure;

use MyFunList\Auth\DuplicateEmail;
use PDO;
use PDOException;
use Throwable;

final class UserRepository
{
    private ?PDO $connection = null;

    public function __construct(private readonly Database $database)
    {
    }

    public function findByEmail(string $email): ?array
    {
        $statement = $this->connection()->prepare(
            'SELECT id, email, display_name, created_at, password_hash, session_version FROM users WHERE email = ? LIMIT 1',
        );
        $statement->execute([$email]);
        $user = $statement->fetch();

        if ($user === false) {
            return null;
        }

        $user['id'] = (string) $user['id'];

        return $user;
    }

    public function findById(string $id): ?array
    {
        $statement = $this->connection()->prepare(
            'SELECT id, email, display_name, created_at FROM users WHERE id = ? LIMIT 1',
        );
        $statement->execute([$id]);
        $user = $statement->fetch();

        if ($user === false) {
            return null;
        }

        $user['id'] = (string) $user['id'];

        return self::accountUser($user);
    }

    public function create(string $email, string $passwordHash): array
    {
        $statement = $this->connection()->prepare(
            'INSERT INTO users (email, password_hash) VALUES (?, ?)',
        );

        try {
            $statement->execute([$email, $passwordHash]);
        } catch (PDOException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                throw new DuplicateEmail(previous: $exception);
            }

            throw $exception;
        }

        // De versie bij de INSERT blijft bepalend, ook als een andere sessie het wachtwoord intussen wijzigt.
        return ['user' => $this->findById((string) $this->connection()->lastInsertId()), 'sessionVersion' => 1];
    }

    public function updateDisplayName(string $id, ?string $displayName): void
    {
        $statement = $this->connection()->prepare("UPDATE users SET
            public_profile_updated_at = CASE WHEN profile_visibility = 'public'
                AND NOT (BINARY display_name <=> BINARY ?) THEN UTC_TIMESTAMP(6) ELSE public_profile_updated_at END,
            display_name = ? WHERE id = ?");
        $statement->execute([$displayName, $displayName, $id]);
    }

    public function profileForId(string $id): ?array
    {
        $statement = $this->connection()->prepare(
            'SELECT id, email, display_name, created_at, username, biography, avatar_url, profile_visibility FROM users WHERE id = ?',
        );
        $statement->execute([$id]);
        $row = $statement->fetch();
        return $row === false ? null : [
            'user' => self::accountUser($row),
            'publicProfile' => [
                'username' => $row['username'], 'biography' => $row['biography'],
                'avatarUrl' => $row['avatar_url'], 'visibility' => $row['profile_visibility'],
            ],
        ];
    }

    public function usernameAvailable(string $username, string $id): bool
    {
        $statement = $this->connection()->prepare('SELECT 1 FROM users WHERE username = ? AND id <> ?');
        $statement->execute([$username, $id]);
        return $statement->fetchColumn() === false;
    }

    public function updateProfile(string $id, ?string $displayName, array $settings): ?array
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            // Bereken de datums vóór de nieuwe waarden en gebruik een numerieke vlag voor publicatie.
            $statement = $connection->prepare(<<<'SQL'
UPDATE users SET
    profile_published_at = CASE WHEN CAST(? AS UNSIGNED) = 1 THEN COALESCE(profile_published_at, UTC_TIMESTAMP(6)) END,
    public_profile_updated_at = CASE WHEN CAST(? AS UNSIGNED) = 1 THEN
        CASE WHEN profile_visibility = 'private' OR public_profile_updated_at IS NULL
            OR NOT (BINARY display_name <=> BINARY ? AND username <=> ?
                AND BINARY biography <=> BINARY ? AND avatar_url <=> ?)
        THEN UTC_TIMESTAMP(6) ELSE public_profile_updated_at END
    END,
    display_name = ?, username = ?, biography = ?, avatar_url = ?, profile_visibility = ?
WHERE id = ?
SQL);
            $fields = [$displayName, $settings['username'], $settings['biography'], $settings['avatarUrl']];
            $visibility = $settings['visibility'];
            $isPublic = (int) ($visibility === 'public');
            $statement->execute([$isPublic, $isPublic, ...$fields, ...$fields, $visibility, $id]);
            $profile = $this->profileForId($id);
            $connection->commit();
            return $profile;
        } catch (Throwable $error) {
            if ($connection->inTransaction()) $connection->rollBack();
            throw $error;
        }
    }

    public function passwordHashForSession(string $id, int $version): ?string
    {
        $statement = $this->connection()->prepare('SELECT password_hash FROM users WHERE id = ? AND session_version = ?');
        $statement->execute([$id, $version]);
        $hash = $statement->fetchColumn();

        return is_string($hash) ? $hash : null;
    }

    public function sessionVersionForId(string $id): ?int
    {
        $statement = $this->connection()->prepare('SELECT session_version FROM users WHERE id = ?');
        $statement->execute([$id]);
        $version = $statement->fetchColumn();
        return $version === false ? null : (int) $version;
    }

    public function rehashPassword(string $id, int $version, string $oldHash, string $newHash): void
    {
        $statement = $this->connection()->prepare(
            'UPDATE users SET password_hash = ? WHERE id = ? AND session_version = ? AND BINARY password_hash = ?',
        );
        $statement->execute([$newHash, $id, $version, $oldHash]);
    }

    public function replacePassword(string $id, int $version, string $newHash, ?PDO $connection = null): bool
    {
        $statement = ($connection ?? $this->connection())->prepare(
            'UPDATE users SET password_hash = ?, session_version = session_version + 1 WHERE id = ? AND session_version = ?',
        );
        $statement->execute([$newHash, $id, $version]);
        return $statement->rowCount() === 1;
    }

    private function connection(): PDO
    {
        return $this->connection ??= $this->database->connect();
    }

    public static function accountUser(array $row): array
    {
        $createdAt = new \DateTimeImmutable($row['created_at'], new \DateTimeZone('UTC'));

        return [
            'id' => (string) $row['id'],
            'email' => $row['email'],
            'displayName' => $row['display_name'],
            'createdAt' => $createdAt->format('Y-m-d\TH:i:s.v\Z'),
        ];
    }
}
