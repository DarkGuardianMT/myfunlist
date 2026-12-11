<?php

declare(strict_types=1);

namespace MyFunList\Infrastructure\Migrations;

use PDO;
use RuntimeException;

final class SchemaReadiness
{
    public const TARGET_IDENTITY_QUERY = 'SELECT SHA2(CONCAT_WS(CHAR(31), DATABASE(), @@hostname, @@port, @@socket), 256)';

    public static function verify(PDO $pdo, string $database, string $directory, array $requirements): void
    {
        $runner = new MigrationRunner($pdo, $directory, $database);
        $status = $runner->status();
        if (array_diff_key($status, $requirements) || array_diff_key($requirements, $status)) {
            throw new RuntimeException('Candidate migration files and schema readiness requirements differ. Update backend/database/readiness.php.');
        }
        if (array_diff_key($runner->appliedVersions(), $status)) {
            throw new RuntimeException('The migration ledger contains versions this release does not recognize. Verify the target and release compatibility.');
        }
        $pending = array_keys(array_filter($status, static fn (string $state): bool => $state === 'pending'));
        if ($pending !== []) {
            throw new RuntimeException('Pending migrations: ' . implode(', ', $pending) . '. Verify the ledger and inspect for partial DDL before the approved migration.');
        }

        $columns = $pdo->query(<<<'SQL'
SELECT CONCAT(table_name, '.', column_name) AS object_name, column_type, is_nullable, column_default
FROM information_schema.columns WHERE table_schema = DATABASE()
SQL)->fetchAll(PDO::FETCH_UNIQUE);
        $objects = $pdo->query(<<<'SQL'
SELECT CONCAT(table_name, '.', constraint_name) FROM information_schema.table_constraints WHERE table_schema = DATABASE()
UNION
SELECT CONCAT(table_name, '.', index_name) FROM information_schema.statistics WHERE table_schema = DATABASE()
SQL)->fetchAll(PDO::FETCH_COLUMN);
        foreach ($requirements as $version => $requirement) {
            $missing = [
                ...array_diff($requirement['columns'] ?? [], array_keys($columns)),
                ...array_diff($requirement['objects'] ?? [], $objects),
            ];
            foreach ($requirement['unsignedIntegerDefaults'] ?? [] as $name => $default) {
                $column = $columns[$name] ?? [];
                if (!preg_match('/^int(?:\(\d+\))? unsigned$/D', $column['column_type'] ?? '')
                    || ($column['is_nullable'] ?? null) !== 'NO'
                    || (string) ($column['column_default'] ?? '') !== (string) $default) {
                    $missing[] = $name . ' (definition)';
                }
            }
            if ($missing !== []) {
                throw new RuntimeException("Schema differs from applied migration $version: " . implode(', ', $missing) . '. Inspect before deployment.');
            }
            foreach ($requirement['singletonRows'] ?? [] as $table) {
                if ($pdo->query("SELECT id FROM $table WHERE id = 1")->fetchColumn() === false) {
                    throw new RuntimeException("Schema differs from applied migration $version: $table (singleton row). Inspect before deployment.");
                }
            }
        }
    }
}
