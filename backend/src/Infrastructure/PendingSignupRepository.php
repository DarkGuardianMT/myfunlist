<?php

declare(strict_types=1);

namespace MyFunList\Infrastructure;

use Closure;
use PDO;
use Throwable;

final class PendingSignupRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function transaction(Closure $operation): mixed
    {
        $this->connection->beginTransaction();
        try {
            $result = $operation($this->connection);
            $this->connection->commit();
            return $result;
        } catch (Throwable $error) {
            if ($this->connection->inTransaction()) $this->connection->rollBack();
            throw $error;
        }
    }

    public function enqueue(string $email): void
    {
        // Laat een bestaand verzoek of een bezorgde link geldig tot de oorspronkelijke vervaldatum.
        $this->connection->prepare(<<<'SQL'
INSERT INTO pending_signups (email, expires_at) VALUES (?, UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE)
ON DUPLICATE KEY UPDATE
    token_digest = IF(expires_at <= UTC_TIMESTAMP(6), NULL, token_digest),
    expires_at = IF(expires_at <= UTC_TIMESTAMP(6), VALUES(expires_at), expires_at)
SQL)->execute([$email]);
    }

    public function nextEmail(): ?string
    {
        $email = $this->connection->query(<<<'SQL'
SELECT email FROM pending_signups WHERE token_digest IS NULL AND expires_at > UTC_TIMESTAMP(6)
ORDER BY expires_at, email LIMIT 1
SQL)->fetchColumn();
        return $email === false ? null : $email;
    }

    public function lock(string $email): ?array
    {
        $statement = $this->connection->prepare('SELECT token_digest FROM pending_signups WHERE email = ? FOR UPDATE');
        $statement->execute([$email]);
        $row = $statement->fetch();
        return $row === false ? null : $row;
    }

    public function issueToken(string $email): ?string
    {
        $token = bin2hex(random_bytes(32));
        $statement = $this->connection->prepare(<<<'SQL'
UPDATE pending_signups SET token_digest = UNHEX(?), expires_at = UTC_TIMESTAMP(6) + INTERVAL 30 MINUTE
WHERE email = ? AND token_digest IS NULL AND expires_at > UTC_TIMESTAMP(6)
SQL);
        $statement->execute([hash('sha256', $token), $email]);
        return $statement->rowCount() === 1 ? $token : null;
    }

    public function tokenEmail(string $digest): ?string
    {
        $statement = $this->connection->prepare(
            'SELECT email FROM pending_signups WHERE token_digest = UNHEX(?) AND expires_at > UTC_TIMESTAMP(6)',
        );
        $statement->execute([$digest]);
        $email = $statement->fetchColumn();
        return $email === false ? null : $email;
    }

    public function consume(string $email, string $digest): bool
    {
        $statement = $this->connection->prepare(
            'DELETE FROM pending_signups WHERE email = ? AND token_digest = UNHEX(?) AND expires_at > UTC_TIMESTAMP(6)',
        );
        $statement->execute([$email, $digest]);
        return $statement->rowCount() === 1;
    }

    public function discard(string $email): void
    {
        $this->connection->prepare('DELETE FROM pending_signups WHERE email = ?')->execute([$email]);
    }

    public function tableExists(): bool
    {
        return $this->connection->query(<<<'SQL'
SELECT 1 FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pending_signups' AND TABLE_TYPE = 'BASE TABLE'
SQL)->fetchColumn() !== false;
    }

    public function prune(): void
    {
        $this->connection->exec('DELETE FROM pending_signups WHERE expires_at <= UTC_TIMESTAMP(6) ORDER BY expires_at LIMIT 100');
    }
}
