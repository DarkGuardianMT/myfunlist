set -euo pipefail
umask 077

baseline=40fb93c275417f786a97fd8daa7eb13275365e67
review=c8eb31d7b8d6ece341436364487f802be3c387d1
cd /home/u403470553/myfunlist-stage
test "$(git rev-parse HEAD)" = "$baseline"
git diff --quiet && git diff --cached --quiet || exit 1
git fetch --quiet origin refs/heads/main
test "$(git rev-parse FETCH_HEAD)" = "$baseline"
git fetch --quiet origin refs/heads/review/public-profiles
test "$(git rev-parse FETCH_HEAD)" = "$review"
test "$(git diff --name-only "$baseline" "$review" -- backend/database/migrations)" = backend/database/migrations/009_add_public_profiles.php
echo 'Pinned staging checkout, main baseline and reviewed migration source verified.'

root=$(mktemp -d /home/u403470553/myfunlist-migration-009.XXXXXX)
trap 'rm -rf -- "$root"' EXIT
mkdir -m 700 "$root/migrations"
cp backend/database/migrations/*.php "$root/migrations/"
git show "$review:backend/database/migrations/009_add_public_profiles.php" > "$root/migrations/009_add_public_profiles.php"
export MIGRATION_ROOT="$root"
cd backend
cat > "$root/verify.php" <<'PHP'
<?php

declare(strict_types=1);

use MyFunList\Config;
use MyFunList\Infrastructure\Database;
use MyFunList\Infrastructure\Migrations\MigrationRunner;

require getcwd() . '/config/environment.php';

$version = '009_add_public_profiles';
$fields = ['username', 'biography', 'avatar_url', 'profile_visibility'];
$tables = ['schema_migrations', 'users', 'media', 'user_media', 'lists', 'list_items',
    'rate_limit_counters', 'open_library_state', 'tier_lists', 'tier_list_tiers', 'tier_list_items'];
$targetSql = 'SELECT SHA2(CONCAT_WS(CHAR(31), DATABASE(), @@hostname, @@port, @@socket), 256)';

function requireCheck(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function snapshot(PDO $db): array
{
    // Lees onder één momentopname en geef alleen de private vergelijking terug.
    $queries = [
        'users' => 'SELECT id, email, password_hash, created_at, updated_at, display_name FROM users ORDER BY id',
        'media' => 'SELECT * FROM media ORDER BY id',
        'library' => 'SELECT * FROM user_media ORDER BY id',
        'lists' => 'SELECT * FROM lists ORDER BY id',
        'memberships' => 'SELECT * FROM list_items ORDER BY list_id, user_media_id',
        'boards' => 'SELECT * FROM tier_lists ORDER BY id',
        'tiers' => 'SELECT * FROM tier_list_tiers ORDER BY list_id, tier_key',
        'placements' => 'SELECT * FROM tier_list_items ORDER BY list_id, tier_key, position',
    ];
    $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
    $db->beginTransaction();
    $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    try {
        $result = [];
        foreach ($queries as $name => $sql) {
            $hash = hash_init('sha256');
            $count = 0;
            $rows = $db->query($sql);
            foreach ($rows as $row) {
                hash_update($hash, json_encode($row, JSON_THROW_ON_ERROR) . "\n");
                $count++;
            }
            $rows->closeCursor();
            $result[$name] = [$count, hash_final($hash)];
        }
        $db->commit();
        return $result;
    } finally {
        if ($db->inTransaction()) $db->rollBack();
        $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
    }
}

function indexes(PDO $db): array
{
    $found = [];
    $rows = $db->query("SELECT table_name, index_name, non_unique, seq_in_index, column_name
        FROM information_schema.statistics WHERE table_schema = DATABASE()
        AND ((table_name = 'users' AND index_name = 'uq_users_username')
            OR (table_name = 'lists' AND index_name = 'idx_lists_public_profile')
            OR (table_name = 'tier_lists' AND index_name = 'idx_tier_lists_public_profile'))
        ORDER BY table_name, index_name, seq_in_index");
    foreach ($rows as $row) {
        $found[$row['index_name']][] = [$row['column_name'], (int) $row['non_unique']];
    }
    return $found;
}

function columns(PDO $db): array
{
    $found = [];
    $rows = $db->query("SELECT column_name, is_nullable, character_maximum_length, collation_name, column_default
        FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users'
        AND column_name IN ('username', 'biography', 'avatar_url', 'profile_visibility')");
    foreach ($rows as $row) $found[$row['column_name']] = $row;
    return $found;
}

function constraints(PDO $db): array
{
    return $db->query("SELECT constraint_name FROM information_schema.table_constraints
        WHERE table_schema = DATABASE() AND table_name = 'users' AND constraint_type = 'CHECK'
        AND constraint_name IN ('chk_users_username', 'chk_users_profile_visibility')
        ORDER BY constraint_name")->fetchAll(PDO::FETCH_COLUMN);
}

$phase = $argv[1] ?? '';
$step = 'target and migration preconditions';
$ddlStarted = false;
try {
    requireCheck(in_array($phase, ['prepare', 'apply'], true), 'invalid phase');
    $env = $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV');
    $tierGate = $_ENV['TIER_LISTS_ENABLED'] ?? $_SERVER['TIER_LISTS_ENABLED'] ?? getenv('TIER_LISTS_ENABLED');
    requireCheck($env === 'production' && $tierGate === 'true', 'environment mismatch');
    $config = Config::database();
    requireCheck(preg_match('/^[a-zA-Z0-9_]+$/D', $config['database']) === 1
        && !in_array(strtolower($config['database']), ['myfunlist_test', 'mysql', 'sys', 'information_schema', 'performance_schema'], true),
        'invalid staging database');
    $db = (new Database())->connect();
    requireCheck($db->query('SELECT DATABASE()')->fetchColumn() === $config['database'], 'database mismatch');
    $root = getenv('MIGRATION_ROOT');
    $runner = new MigrationRunner($db, "$root/migrations", $config['database']);
    $status = $runner->status();
    $ledger = $db->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
    requireCheck(count($status) === 9 && ($status[$version] ?? null) === 'pending'
        && $ledger === array_keys(array_filter($status, static fn (string $state): bool => $state === 'applied'))
        && count($ledger) === 8 && str_starts_with($ledger[7], '008_')
        && columns($db) === [] && indexes($db) === [] && constraints($db) === [], 'unexpected or partial migration state');
    $target = $db->query($targetSql)->fetchColumn();
    requireCheck(is_string($target) && preg_match('/^[a-f0-9]{64}$/D', $target) === 1, 'invalid database identity');
    $engines = $db->query("SELECT table_name, engine FROM information_schema.tables
        WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' ORDER BY table_name")->fetchAll(PDO::FETCH_KEY_PAIR);
    requireCheck(array_diff($tables, array_keys($engines)) === [] && array_diff($engines, ['InnoDB']) === [], 'inconsistent backup scope');

    if ($phase === 'prepare') {
        $step = 'private backup configuration';
        $quote = static fn ($value) => '"' . str_replace(["\\", "\"", "\n", "\r", "\t"], ["\\\\", "\\\"", "\\n", "\\r", "\\t"], (string) $value) . '"';
        $ini = "[client]\nhost=" . $quote($config['host']) . "\nport=" . $quote($config['port'])
            . "\nuser=" . $quote($config['username']) . "\npassword=" . $quote($config['password']) . "\n";
        requireCheck(file_put_contents("$root/client.cnf", $ini) === strlen($ini) && chmod("$root/client.cnf", 0600)
            && file_put_contents("$root/database", $config['database'] . "\n")
            && file_put_contents("$root/target", "$target\n")
            && file_put_contents("$root/target-query", "$targetSql;\n")
            && file_put_contents("$root/tables", implode("\n", array_keys($engines)) . "\n"), 'could not prepare native backup');
        echo "Staging identity verified. Migrations 001 through 008 are applied and migration 009 is pending without partial objects.\n";
        exit(0);
    }

    $step = 'backup identity and checksum';
    $backup = getenv('BACKUP_DIR');
    $manifest = file_get_contents("$backup/database.sql.gz.sha256");
    requireCheck(hash_equals($target, trim(file_get_contents("$backup/database.identity") ?: ''))
        && preg_match('/^([a-f0-9]{64})  database\.sql\.gz\n$/D', $manifest ?: '', $digest) === 1
        && hash_equals($digest[1], hash_file('sha256', "$backup/database.sql.gz") ?: ''), 'wrong target or missing verified dump');

    $step = 'pre-migration application data snapshot';
    $before = snapshot($db);
    $db->exec('SET SESSION lock_wait_timeout = 20');
    $step = 'migration 009 DDL';
    $ddlStarted = true;
    $result = $runner->migrate();
    $step = 'post-migration ledger and schema';
    $afterLedger = $db->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
    requireCheck(($result[$version] ?? null) === 'applied' && $afterLedger === [...$ledger, $version]
        && ($runner->status()[$version] ?? null) === 'applied', 'ledger mismatch');
    $schema = columns($db);
    requireCheck(count($schema) === count($fields) && $schema['username']['collation_name'] === 'ascii_general_ci'
        && (int) $schema['username']['character_maximum_length'] === 30
        && (int) $schema['biography']['character_maximum_length'] === 500
        && (int) $schema['avatar_url']['character_maximum_length'] === 2048
        && $schema['username']['is_nullable'] === 'YES' && $schema['biography']['is_nullable'] === 'YES'
        && $schema['avatar_url']['is_nullable'] === 'YES' && $schema['profile_visibility']['is_nullable'] === 'NO'
        && trim((string) $schema['profile_visibility']['column_default'], "'") === 'private'
        && constraints($db) === ['chk_users_profile_visibility', 'chk_users_username']
        && indexes($db) === [
            'idx_lists_public_profile' => [['user_id', 1], ['visibility', 1], ['id', 1]],
            'idx_tier_lists_public_profile' => [['user_id', 1], ['visibility', 1], ['id', 1]],
            'uq_users_username' => [['username', 0]],
        ], 'schema objects mismatch');
    $step = 'default visibility and preserved application data';
    requireCheck((int) $db->query("SELECT COUNT(*) FROM users WHERE profile_visibility <> 'private'
        OR username IS NOT NULL OR biography IS NOT NULL OR avatar_url IS NOT NULL")->fetchColumn() === 0,
        'existing accounts are not private and unset');
    requireCheck($before === snapshot($db), 'existing account, Library, list, or sharing data changed');
    echo "Migration 009 applied and verified. All existing profiles are Private with no username or profile data.\n";
    echo "Username uniqueness, profile checks and both public-list indexes match. Account, Library, list and sharing rows matched their pre-migration counts and digests.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "Staging verification failed during $step. Stop and inspect before any retry or deployment.\n");
    if ($ddlStarted) {
        try {
            $recorded = ($runner->status()[$version] ?? '') === 'applied' ? 'recorded' : 'not recorded';
            fwrite(STDERR, "Read-only inspection: migration $recorded, " . count(columns($db))
                . " profile columns, " . count(indexes($db)) . " target indexes, " . count(constraints($db)) . " profile checks.\n");
        } catch (Throwable) {
            fwrite(STDERR, "Read-only inspection did not complete. Inspect private host state.\n");
        }
    }
    exit(1);
}
PHP
php -l "$root/verify.php"
php -l "$root/migrations/009_add_public_profiles.php"
php -d display_errors=0 -d log_errors=0 "$root/verify.php" prepare

unset MYSQL_PWD
dump_program=$(command -v mariadb-dump || command -v mysqldump)
mysql_program=$(command -v mariadb || command -v mysql)
dump_options=(--single-transaction --quick --skip-lock-tables --default-character-set=utf8mb4)
"$dump_program" --no-defaults --help > "$root/dump-help" 2>/dev/null
if grep -q -- '--no-tablespaces' "$root/dump-help"; then
  dump_options+=(--no-tablespaces)
fi
IFS= read -r database < "$root/database"
if ! "$mysql_program" --defaults-file="$root/client.cnf" --batch --skip-column-names "$database" \
    < "$root/target-query" > "$root/native-target" 2>"$root/client-error" \
    || ! cmp -s "$root/target" "$root/native-target"; then
  echo 'The native client did not verify the same staging identity as PDO.' >&2
  exit 1
fi
backup=$(mktemp -d /home/u403470553/myfunlist-backup-before-009.XXXXXX)
test "$(stat -c %a "$backup")" = 700
if ! LC_ALL=C "$dump_program" --defaults-file="$root/client.cnf" "${dump_options[@]}" "$database" \
    2>"$root/dump-error" | gzip -c > "$backup/database.sql.gz"; then
  rm -f -- "$backup/database.sql.gz"
  rmdir -- "$backup"
  echo 'Native staging dump failed before migration. Inspect private host state.' >&2
  exit 1
fi
rm -f -- "$root/client.cnf"
gzip -t "$backup/database.sql.gz"
gzip -dc "$backup/database.sql.gz" \
  | awk '/^CREATE TABLE / { print $3 } /^-- Dump completed on / { complete = 1 } END { if (!complete) exit 1 }' > "$root/dump-tables"
while IFS= read -r table; do
  grep -Fxq -- "\`$table\`" "$root/dump-tables"
done < "$root/tables"
cp "$root/target" "$backup/database.identity"
(cd "$backup"; sha256sum database.sql.gz > database.sql.gz.sha256; sha256sum --status -c database.sql.gz.sha256)
for file in database.sql.gz database.sql.gz.sha256 database.identity; do
  test "$(stat -c %a "$backup/$file")" = 600
done
echo 'Private native backup retained outside Git and the web root. Identity, gzip, SHA-256, completion marker and table coverage verified.'
export BACKUP_DIR="$backup"
php -d display_errors=0 -d log_errors=0 "$root/verify.php" apply
