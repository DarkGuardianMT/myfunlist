set -euo pipefail
umask 077
release=$1
marker=$2
mode=$3
[[ "$release" == e6fec9ec6ba31168cf46dd5455fc266c35ac4d02 && "$marker" =~ ^[a-f0-9]{20}$ ]]
[[ "$mode" == verify || "$mode" == cleanup ]]
cd /home/u403470553/myfunlist-stage
test "$(git rev-parse HEAD)" = "$release"
git diff --quiet && git diff --cached --quiet || exit 1
cd backend
export MYFUNLIST_SMOKE_MARKER="$marker" MYFUNLIST_SMOKE_MODE="$mode"
php -d display_errors=0 -d log_errors=0 <<'PHP'
<?php

declare(strict_types=1);

use MyFunList\Config;
use MyFunList\Infrastructure\Database;

require getcwd() . '/config/environment.php';

try {
    $mode = getenv('MYFUNLIST_SMOKE_MODE');
    $marker = getenv('MYFUNLIST_SMOKE_MARKER');
    $db = (new Database())->connect();
    $config = Config::database();
    $env = $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV');
    if ($env !== 'production' || $config['database'] === 'myfunlist_test'
        || $db->query('SELECT DATABASE()')->fetchColumn() !== $config['database']
        || (int) $db->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '009_add_public_profiles'")->fetchColumn() !== 1
        || !preg_match('/^[a-f0-9]{20}$/D', $marker)) throw new RuntimeException();
    $emails = ["release25-$marker-a@example.test", "release25-$marker-b@example.test"];
    $read = $db->prepare('SELECT id FROM users WHERE email IN (?, ?)');
    if ($mode === 'verify') {
        $read->execute($emails);
        if ($read->fetchAll() !== []) throw new RuntimeException();
        echo "Deployed release commit, migration 009 and unused synthetic identities verified.\n";
        exit(0);
    }
    if ($mode !== 'cleanup') throw new RuntimeException();
    $db->beginTransaction();
    $lock = $db->prepare('SELECT id, email, username FROM users WHERE email IN (?, ?) FOR UPDATE');
    $lock->execute($emails);
    $accounts = $lock->fetchAll();
    $names = ["p25_{$marker}_a", "p25_{$marker}_new"];
    foreach ($accounts as $account) {
        if (!in_array($account['email'], $emails, true) || ($account['username'] !== null
            && ($account['email'] !== $emails[0] || !in_array($account['username'], $names, true)))) {
            throw new RuntimeException();
        }
    }
    $delete = $db->prepare('DELETE FROM users WHERE id = ? AND email = ?');
    foreach ($accounts as $account) {
        $delete->execute([$account['id'], $account['email']]);
        if ($delete->rowCount() !== 1) throw new RuntimeException();
        foreach (['user_media', 'lists', 'tier_lists'] as $table) {
            $count = $db->prepare("SELECT COUNT(*) FROM $table WHERE user_id = ?");
            $count->execute([$account['id']]);
            if ((int) $count->fetchColumn() !== 0) throw new RuntimeException();
        }
    }
    $db->commit();
    $read->execute($emails);
    if ($read->fetchAll() !== []) throw new RuntimeException();
    echo "Scoped synthetic account cleanup verified. Owned Library entries and both list types were checked after cascading deletion.\n";
} catch (Throwable) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    fwrite(STDERR, "Staging target or scoped synthetic cleanup verification failed. Inspect private host state.\n");
    exit(1);
}
PHP
