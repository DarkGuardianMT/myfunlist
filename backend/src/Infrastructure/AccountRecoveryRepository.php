<?php

declare(strict_types=1);

namespace MyFunList\Infrastructure;

use Closure;
use PDO;
use Throwable;

final class AccountRecoveryRepository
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

    public function enqueue(string $purpose, ?string $email, ?string $userId = null, ?int $version = null): void
    {
        $this->connection->prepare(<<<'SQL'
INSERT INTO account_mail_queue (purpose, requested_email, user_id, session_version, expires_at)
VALUES (?, ?, ?, ?, TIMESTAMPADD(MINUTE, ?, UTC_TIMESTAMP(6)))
SQL)->execute([$purpose, $email, $userId, $version, $purpose === 'notice' ? 2880 : 10]);
    }

    public function nextMailId(): ?string
    {
        $id = $this->connection->query(<<<'SQL'
SELECT id FROM account_mail_queue WHERE available_at <= UTC_TIMESTAMP(6) AND expires_at > UTC_TIMESTAMP(6)
ORDER BY (purpose = 'notice') DESC, id LIMIT 1
SQL)->fetchColumn();
        return $id === false ? null : (string) $id;
    }

    public function lockMail(string $id): ?array
    {
        $statement = $this->connection->prepare(<<<'SQL'
SELECT purpose, requested_email, user_id, session_version, queued_at FROM account_mail_queue
WHERE id = ? AND available_at <= UTC_TIMESTAMP(6) AND expires_at > UTC_TIMESTAMP(6) FOR UPDATE
SQL);
        $statement->execute([$id]);
        $job = $statement->fetch();
        return $job === false ? null : $job;
    }

    public function discardMail(string $id): void
    {
        $this->connection->prepare('DELETE FROM account_mail_queue WHERE id = ?')->execute([$id]);
    }

    public function deferMail(string $id, int $seconds): void
    {
        $this->connection->prepare(
            'UPDATE account_mail_queue SET available_at = TIMESTAMPADD(SECOND, ?, UTC_TIMESTAMP(6)) WHERE id = ?',
        )->execute([$seconds, $id]);
    }

    public function pruneQueue(): void
    {
        // Lees eerst sleutels zonder vergrendeling, zodat parallelle inserts hun eigen positie houden.
        $ids = $this->connection->query(<<<'SQL'
SELECT id FROM account_mail_queue WHERE expires_at <= UTC_TIMESTAMP(6) ORDER BY expires_at LIMIT 100
SQL)->fetchAll(PDO::FETCH_COLUMN);
        if ($ids !== []) {
            $placeholders = implode(', ', array_fill(0, count($ids), '?'));
            $this->connection->prepare("DELETE FROM account_mail_queue WHERE id IN ($placeholders)")->execute($ids);
        }
    }

    public function lockUser(string $subject, bool $byEmail = false): ?array
    {
        $key = $byEmail ? 'email' : 'id';
        $statement = $this->connection->prepare(
            "SELECT id, email, email_verified_at, session_version, password_reset_at FROM users WHERE $key = ? FOR UPDATE",
        );
        $statement->execute([$subject]);
        $row = $statement->fetch();
        return $row === false ? null : $row;
    }

    public function isVerified(string $userId, int $version): bool
    {
        $statement = $this->connection->prepare('SELECT email_verified_at FROM users WHERE id = ? AND session_version = ?');
        $statement->execute([$userId, $version]);
        $verifiedAt = $statement->fetchColumn();
        return is_string($verifiedAt);
    }

    public function issueToken(array $user, string $purpose, int $lifetimeSeconds): string
    {
        $token = bin2hex(random_bytes(32));
        $this->connection->prepare(<<<'SQL'
INSERT INTO account_recovery_tokens (digest, user_id, purpose, email_digest, session_version, expires_at)
VALUES (UNHEX(?), ?, ?, UNHEX(?), ?, TIMESTAMPADD(SECOND, ?, UTC_TIMESTAMP(6)))
SQL)->execute([hash('sha256', $token), $user['id'], $purpose, hash('sha256', $user['email']),
            $user['session_version'], $lifetimeSeconds]);
        return $token;
    }

    public function tokenOwner(string $digest, string $purpose): ?string
    {
        $statement = $this->connection->prepare(<<<'SQL'
SELECT user_id FROM account_recovery_tokens WHERE digest = UNHEX(?) AND purpose = ? AND expires_at > UTC_TIMESTAMP(6)
SQL);
        $statement->execute([$digest, $purpose]);
        $id = $statement->fetchColumn();
        return $id === false ? null : (string) $id;
    }

    public function hasLiveToken(array $user, string $purpose, ?string $digest = null): bool
    {
        $sql = <<<'SQL'
SELECT 1 FROM account_recovery_tokens WHERE user_id = ? AND purpose = ? AND email_digest = UNHEX(?)
AND session_version = ? AND expires_at > UTC_TIMESTAMP(6)
SQL;
        $params = [$user['id'], $purpose, hash('sha256', $user['email']), $user['session_version']];
        if ($digest !== null) {
            $sql .= ' AND digest = UNHEX(?)';
            $params[] = $digest;
        }
        $statement = $this->connection->prepare($sql . ' LIMIT 1 FOR UPDATE');
        $statement->execute($params);
        return $statement->fetchColumn() !== false;
    }

    public function discardTokens(string $id, string $purpose): void
    {
        $this->connection->prepare('DELETE FROM account_recovery_tokens WHERE user_id = ? AND purpose = ?')
            ->execute([$id, $purpose]);
    }

    public function recordPasswordReset(string $id): void
    {
        $this->connection->prepare('UPDATE users SET password_reset_at = UTC_TIMESTAMP(6) WHERE id = ?')->execute([$id]);
    }

    public function verifyEmail(string $id): void
    {
        $this->connection->prepare('UPDATE users SET email_verified_at = UTC_TIMESTAMP(6) WHERE id = ?')->execute([$id]);
    }

    public function pruneTokens(): void
    {
        $this->connection->exec(
            'DELETE FROM account_recovery_tokens WHERE expires_at <= UTC_TIMESTAMP(6) ORDER BY expires_at LIMIT 100',
        );
    }
}
