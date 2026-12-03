set -euo pipefail
umask 077

release=$1
marker=$2
mode=$3
board=$4
review=ec0109f52c3bb42c93da62f1d748fefb8b41d684
baseline=131ee6bfe993a85e138b8abaf11c5472425f52f8
[[ "$release" == 359c8037804a5388dd04a6f756219b676d68c796 && "$marker" =~ ^[a-f0-9]{16}$ ]]
[[ "$mode" == verify || "$mode" == deleted || "$mode" == cleanup ]]
[[ "$board" == none || "$board" =~ ^[1-9][0-9]{0,19}$ ]]
cd /home/u403470553/myfunlist-stage
test "$(git rev-parse HEAD)" = "$release"
test "$(git rev-parse HEAD^)" = "$baseline"
test "$(git rev-parse HEAD^{tree})" = "$(git rev-parse "$review^{tree}")"
git diff --quiet && git diff --cached --quiet || exit 1
cd backend
export COVER_MARKER="$marker" COVER_MODE="$mode" COVER_BOARD="$board"

php -d display_errors=0 -d log_errors=0 <<'PHP'
<?php

declare(strict_types=1);

use MyFunList\Config;
use MyFunList\Infrastructure\Database;

function checkFixture(bool $valid): void
{
    if (!$valid) throw new RuntimeException();
}

function verifyGone(PDO $db, string $board): void
{
    checkFixture(preg_match('/^[1-9][0-9]{0,19}$/D', $board) === 1);
    foreach (['tier_lists' => 'id', 'tier_list_tiers' => 'list_id', 'tier_list_items' => 'list_id', 'tier_list_covers' => 'list_id'] as $table => $column) {
        $count = $db->prepare("SELECT COUNT(*) FROM $table WHERE $column = ?");
        $count->execute([$board]);
        checkFixture((int) $count->fetchColumn() === 0);
    }
}

try {
    require getcwd() . '/config/environment.php';
    $env = $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV');
    $marker = getenv('COVER_MARKER');
    $mode = getenv('COVER_MODE');
    $board = getenv('COVER_BOARD');
    $config = Config::database();
    checkFixture($env === 'production' && $config['database'] !== 'myfunlist_test'
        && preg_match('/^[a-f0-9]{16}$/D', $marker) === 1);
    $db = (new Database())->connect();
    checkFixture($db->query('SELECT DATABASE()')->fetchColumn() === $config['database']
        && $db->query('SELECT @@session.time_zone')->fetchColumn() === '+00:00'
        && !$db->getAttribute(PDO::ATTR_EMULATE_PREPARES));
    $ledger = $db->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
    checkFixture(count($ledger) === 11 && $ledger[9] === '010_add_community_discovery' && $ledger[10] === '011_add_tier_list_covers');
    $target = $db->query('SELECT SHA2(CONCAT_WS(CHAR(31), DATABASE(), @@hostname, @@port, @@socket), 256)')->fetchColumn();
    $backups = glob('/home/u403470553/myfunlist-backup-before-011.*/database.identity') ?: [];
    checkFixture(in_array($target, array_map(static fn (string $file): string => trim(file_get_contents($file) ?: ''), $backups), true));

    $emails = ["release28-$marker-a@example.test", "release28-$marker-b@example.test"];
    $names = [$emails[0] => "cover_{$marker}_a", $emails[1] => "cover_{$marker}_b"];
    $accounts = $db->prepare('SELECT id FROM users WHERE email IN (?, ?)');
    if ($mode === 'verify') {
        $accounts->execute($emails);
        checkFixture($accounts->fetchAll() === []);
        echo "Deployed squash checkout matches the reviewed tree. Ledger through 011, backup identity and unused synthetic account scope verified.\n";
        exit(0);
    }
    if ($mode === 'deleted') {
        verifyGone($db, $board);
        $accounts->execute($emails);
        checkFixture(count($accounts->fetchAll()) === 2);
        echo "Read-only SQL verified API board deletion already removed its cover and placements while both synthetic accounts still existed.\n";
        exit(0);
    }

    checkFixture($mode === 'cleanup');
    $db->beginTransaction();
    $lock = $db->prepare('SELECT id, email, username FROM users WHERE email IN (?, ?) FOR UPDATE');
    $lock->execute($emails);
    $delete = $db->prepare('DELETE FROM users WHERE id = ? AND email = ?');
    foreach ($lock->fetchAll() as $account) {
        checkFixture(isset($names[$account['email']]) && ($account['username'] === null || $account['username'] === $names[$account['email']]));
        $owned = $db->prepare('SELECT id, title FROM tier_lists WHERE user_id = ?');
        $owned->execute([$account['id']]);
        $boards = $owned->fetchAll();
        foreach ($boards as $record) checkFixture($record['title'] === "PR28 $marker Tier cover");
        $delete->execute([$account['id'], $account['email']]);
        checkFixture($delete->rowCount() === 1);
        foreach ($boards as $record) verifyGone($db, (string) $record['id']);
    }
    $accounts->execute($emails);
    checkFixture($accounts->fetchAll() === []);
    if ($board !== 'none') verifyGone($db, $board);
    $db->commit();
    echo "Cleanup verified for both synthetic accounts and their cover data.\n";
} catch (Throwable) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    fwrite(STDERR, "Staging checkout, scoped fixtures or cleanup verification failed. Inspect private host state.\n");
    exit(1);
}
PHP
