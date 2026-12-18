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
SELECT CONCAT(table_name, '.', column_name) AS object_name, column_type, is_nullable, column_default,
    extra, generation_expression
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
            foreach ($requirement['storedByteLengths'] ?? [] as $name => $source) {
                if (!self::isStoredByteLength($columns[$name] ?? [], $source)) {
                    $missing[] = $name . ' (stored byte length)';
                }
            }
            foreach ($requirement['coveringIndexes'] ?? [] as $name => $expectedColumns) {
                if (!self::hasCoveringIndex($pdo, $name, $expectedColumns)) {
                    $missing[] = $name . ' (covering index)';
                }
            }
            foreach ($requirement['uniqueIndexes'] ?? [] as $name => $expectedColumns) {
                if (!self::hasCoveringIndex($pdo, $name, $expectedColumns, unique: true)) {
                    $missing[] = $name . ' (unique index)';
                }
            }
            foreach ($requirement['innodbTables'] ?? [] as $table) {
                $engine = $pdo->prepare('SELECT engine FROM information_schema.tables
                    WHERE table_schema = DATABASE() AND table_name = ?');
                $engine->execute([$table]);
                if (strcasecmp((string) $engine->fetchColumn(), 'InnoDB') !== 0) {
                    $missing[] = $table . ' (InnoDB engine)';
                }
            }
            if ($missing !== []) {
                throw new RuntimeException("Schema differs from applied migration $version: " . implode(', ', $missing) . '. Inspect before deployment.');
            }
            foreach ($requirement['singletonRows'] ?? [] as $table) {
                if (array_map('intval', $pdo->query("SELECT id FROM $table LIMIT 2")->fetchAll(PDO::FETCH_COLUMN)) !== [1]) {
                    throw new RuntimeException("Schema differs from applied migration $version: $table (singleton row). Inspect before deployment.");
                }
            }
        }
    }

    private static function isStoredByteLength(array $column, string $source): bool
    {
        $expression = trim($column['generation_expression'] ?? '');
        $source = preg_quote($source, '/');
        // MySQL kan OCTET_LENGTH normaliseren tot het synoniem LENGTH voor dezelfde BLOB.
        return preg_match('/^int(?:\(\d+\))? unsigned$/iD', $column['column_type'] ?? '') === 1
            && preg_match('/\b(?:stored|persistent)\s+generated\b/i', $column['extra'] ?? '') === 1
            && preg_match('/^(?:\(\s*)*(?:octet_length|length)\s*\(\s*(?:\(\s*)*(?:' . $source . '|`'
                . $source . '`)(?:\s*\))*\s*\)$/iD', $expression) === 1;
    }

    private static function hasCoveringIndex(PDO $pdo, string $name, array $expected, bool $unique = false): bool
    {
        [$table, $index] = explode('.', $name, 2);
        $statement = $pdo->prepare('SELECT * FROM information_schema.statistics
            WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? ORDER BY seq_in_index');
        $statement->execute([$table, $index]);
        $parts = $statement->fetchAll();
        if (count($parts) !== count($expected)) return false;
        foreach ($parts as $offset => $part) {
            $part = array_change_key_case($part, CASE_LOWER);
            if (($part['column_name'] ?? null) !== $expected[$offset] || (int) $part['seq_in_index'] !== $offset + 1
                || $part['sub_part'] !== null || $part['index_type'] !== 'BTREE'
                || ($unique && (int) $part['non_unique'] !== 0)
                || ($part['is_visible'] ?? 'YES') !== 'YES' || ($part['ignored'] ?? 'NO') !== 'NO') {
                return false;
            }
        }
        return true;
    }
}
