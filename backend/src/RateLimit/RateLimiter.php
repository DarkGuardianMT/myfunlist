<?php

declare(strict_types=1);

namespace MyFunList\RateLimit;

use MyFunList\Infrastructure\Database;
use MyFunList\Infrastructure\DatabaseUnavailable;
use PDO;
use PDOException;

final class RateLimiter
{
    private const TEST_SECRET = 'myfunlist-test-only-rate-limit-secret-never-use-in-production';

    public function __construct(
        private readonly Database $database,
        private readonly array $policies,
        private readonly ?string $secret = null,
        private readonly ?\Closure $clock = null,
    ) {
    }

    public function check(string $policy, string $subject): ?int
    {
        $settings = $this->policies[$policy] ?? null;
        if (!is_array($settings) || !is_int($settings['limit'] ?? null)
            || !is_int($settings['window'] ?? null) || $settings['limit'] < 1
            || $settings['window'] < 1) {
            throw new RateLimitUnavailable('Invalid rate limit policy.');
        }

        $secret = $this->secret ?? $this->configuredSecret();
        $now = ($this->clock ?? static fn (): int => time())();
        $start = intdiv($now, $settings['window']) * $settings['window'];
        $end = $start + $settings['window'];
        $hash = hash_hmac('sha256', $policy . ':' . $subject, $secret);

        try {
            $connection = $this->database->connect();
            // De unieke sleutel en atomaire upsert delen de teller veilig tussen PHP-processen.
            $increment = $connection->prepare(<<<'SQL'
INSERT INTO rate_limit_counters (policy, subject_hash, window_start, request_count, expires_at)
VALUES (?, ?, ?, 1, ?)
ON DUPLICATE KEY UPDATE request_count = LEAST(request_count + 1, 4294967295)
SQL);
            $increment->execute([$policy, $hash, $start, gmdate('Y-m-d H:i:s', $end)]);
            $select = $connection->prepare(<<<'SQL'
SELECT request_count FROM rate_limit_counters
WHERE policy = ? AND subject_hash = ? AND window_start = ?
SQL);
            $select->execute([$policy, $hash, $start]);
            $storedCount = $select->fetchColumn();
            if ($storedCount === false) {
                throw new RateLimitUnavailable('Rate limit counter unavailable.');
            }
            $count = (int) $storedCount;

            if (random_int(1, 20) === 1) {
                $this->cleanup($connection, $now);
            }

            return $count > $settings['limit'] ? max(1, $end - $now) : null;
        } catch (PDOException|DatabaseUnavailable $exception) {
            throw new RateLimitUnavailable('Rate limit storage unavailable.', previous: $exception);
        }
    }

    public function admit(array $buckets, ?PDO $connection = null, ?\Closure $beforeCommit = null): ?\Closure
    {
        $secret = $this->secret ?? $this->configuredSecret();
        $ownTransaction = $connection === null;
        ksort($buckets, SORT_STRING);
        foreach ($buckets as &$subjects) {
            $subjects = (array) $subjects;
            sort($subjects, SORT_STRING);
        }
        unset($subjects);

        for ($attempt = 0; ; $attempt++) {
            $committing = false;
            try {
                if ($ownTransaction) {
                    $connection ??= $this->database->connect(2);
                    $connection->exec('SET SESSION innodb_lock_wait_timeout = 1, lock_wait_timeout = 1');
                    $connection->beginTransaction();
                } elseif (!$connection->inTransaction()) {
                    throw new RateLimitUnavailable('Rate limit admission requires a transaction.');
                }
                $keys = $this->lockAdmission($connection, $buckets, $secret);
                $increment = $connection->prepare(<<<'SQL'
UPDATE rate_limit_counters SET request_count = request_count + 1
WHERE policy = ? AND subject_hash = ? AND window_start = ?
SQL);
                foreach ($keys as $key) $increment->execute($key);
                if ($beforeCommit !== null) $beforeCommit();
                if (!$ownTransaction) return null;
                $committing = true;
                if (!$connection->commit()) throw new RateLimitUnavailable('Rate limit commit unavailable.');
                return function () use ($connection, &$keys): void {
                    if ($keys === []) return;
                    $this->refund($connection, $keys);
                    $keys = [];
                };
            } catch (\Throwable $error) {
                if ($ownTransaction && $connection?->inTransaction()) {
                    try {
                        if (!$connection->rollBack()) throw new RateLimitUnavailable('Rate limit rollback unavailable.');
                    } catch (PDOException $rollbackError) {
                        throw new RateLimitUnavailable('Rate limit rollback unavailable.', previous: $rollbackError);
                    }
                }
                if ($ownTransaction && !$committing && $attempt === 0 && $error instanceof PDOException
                    && in_array((int) ($error->errorInfo[1] ?? 0), [1205, 1213], true)) {
                    usleep(20000);
                    continue;
                }
                if ($error instanceof PDOException || $error instanceof DatabaseUnavailable) {
                    throw new RateLimitUnavailable('Rate limit storage unavailable.', previous: $error);
                }
                throw $error;
            }
        }
    }

    private function lockAdmission(PDO $connection, array $buckets, string $secret): array
    {
        $now = ($this->clock ?? static fn (): int => time())();
        // Alle vensters gebruiken dezelfde klok en dezelfde vergrendelvolgorde.
        $lock = $connection->prepare(<<<'SQL'
INSERT INTO rate_limit_counters (policy, subject_hash, window_start, request_count, expires_at)
VALUES (?, ?, ?, 0, ?)
ON DUPLICATE KEY UPDATE request_count = request_count
SQL);
        $read = $connection->prepare(<<<'SQL'
SELECT request_count FROM rate_limit_counters
WHERE policy = ? AND subject_hash = ? AND window_start = ? FOR UPDATE
SQL);
        $keys = [];
        $personalRetry = 0;
        $sharedRetry = 0;
        $providerWideRetry = 0;
        foreach ($buckets as $policy => $subjects) {
            $rule = $this->policies[$policy] ?? null;
            if (!is_int($rule['limit'] ?? null) || $rule['limit'] < 1
                || !is_int($rule['window'] ?? null) || $rule['window'] < 1) {
                throw new RateLimitUnavailable('Invalid rate limit policy.');
            }
            $offset = $rule['offset'] ?? 0;
            $start = intdiv($now - $offset, $rule['window']) * $rule['window'] + $offset;
            $end = $start + $rule['window'];
            foreach ($subjects as $subject) {
                $key = [$policy, hash_hmac('sha256', $policy . ':' . $subject, $secret), $start];
                $lock->execute([...$key, gmdate('Y-m-d H:i:s', $end)]);
                $read->execute($key);
                $count = $read->fetchColumn();
                if ($count === false) throw new RateLimitUnavailable('Rate limit counter unavailable.');
                if ((int) $count >= $rule['limit']) {
                    if ($rule['shared'] ?? false) $sharedRetry = max($sharedRetry, $end - $now);
                    else $personalRetry = max($personalRetry, $end - $now);
                    if ($rule['provider_wide'] ?? false) $providerWideRetry = max($providerWideRetry, $end - $now);
                }
                $keys[] = $key;
            }
        }
        if ($personalRetry || $sharedRetry) {
            throw new RateLimitExceeded(max($personalRetry, $sharedRetry), $personalRetry === 0, $providerWideRetry);
        }

        return $keys;
    }

    private function refund(PDO $connection, array $keys): void
    {
        try {
            $connection->beginTransaction();
            $decrement = $connection->prepare(<<<'SQL'
UPDATE rate_limit_counters SET request_count = request_count - 1
WHERE policy = ? AND subject_hash = ? AND window_start = ? AND request_count > 0
SQL);
            foreach ($keys as $key) $decrement->execute($key);
            $connection->commit();
        } catch (PDOException) {
            try {
                if ($connection->inTransaction()) $connection->rollBack();
            } catch (PDOException) {
                // Herhaal geen terugboeking waarvan de uitkomst onzeker is.
            }
            error_log('Unused provider admission could not be refunded.');
        }
    }

    public function cleanup(PDO $connection, int $now): void
    {
        // Een begrensde opruimstap voorkomt langdurige vergrendeling bij veel verlopen vensters.
        $delete = $connection->prepare(<<<'SQL'
DELETE FROM rate_limit_counters WHERE expires_at <= ? ORDER BY expires_at LIMIT 100
SQL);
        $delete->execute([gmdate('Y-m-d H:i:s', $now)]);
    }

    private function configuredSecret(): string
    {
        $value = $_ENV['RATE_LIMIT_SECRET'] ?? $_SERVER['RATE_LIMIT_SECRET'] ?? getenv('RATE_LIMIT_SECRET');
        if (is_string($value) && strlen($value) >= 32) {
            return $value;
        }
        $environment = $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV');
        if ($environment === 'testing') {
            return self::TEST_SECRET;
        }
        throw new RateLimitUnavailable('Rate limit secret is unavailable.');
    }
}
