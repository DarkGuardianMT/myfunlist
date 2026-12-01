set -euo pipefail
umask 077

release=$1
marker=$2
mode=$3
[[ "$release" == 131ee6bfe993a85e138b8abaf11c5472425f52f8 && "$marker" =~ ^[a-f0-9]{16}$ ]]
[[ "$mode" == verify || "$mode" == snapshot || "$mode" == cleanup ]]
cd /home/u403470553/myfunlist-stage
test "$(git rev-parse HEAD)" = "$release"
git diff --quiet && git diff --cached --quiet || exit 1
cd backend
export HOTFIX_MARKER="$marker" HOTFIX_MODE="$mode"
if [[ "$mode" == snapshot ]]; then
  [[ "$4" =~ ^[1-9][0-9]{0,19}$ && "$5" =~ ^[1-9][0-9]{0,19}$ ]]
  export HOTFIX_CUSTOM_ID="$4" HOTFIX_TIER_ID="$5"
fi

php -d display_errors=0 -d log_errors=0 <<'PHP'
<?php

declare(strict_types=1);

use MyFunList\Config;
use MyFunList\Infrastructure\Database;

function requireFixtureCheck(bool $valid): void
{
    if (!$valid) throw new RuntimeException();
}

try {
    require getcwd() . '/config/environment.php';
    $env = $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV');
    $config = Config::database();
    $marker = getenv('HOTFIX_MARKER');
    $mode = getenv('HOTFIX_MODE');
    requireFixtureCheck($env === 'production' && $config['database'] !== 'myfunlist_test'
        && preg_match('/^[a-f0-9]{16}$/D', $marker) === 1);
    $db = (new Database())->connect();
    requireFixtureCheck($db->query('SELECT DATABASE()')->fetchColumn() === $config['database']
        && $db->query('SELECT version FROM schema_migrations ORDER BY version DESC LIMIT 1')->fetchColumn() === '010_add_community_discovery'
        && $db->query('SELECT @@session.time_zone')->fetchColumn() === '+00:00'
        && !$db->getAttribute(PDO::ATTR_EMULATE_PREPARES));
    $emails = ["release27-$marker-a@example.test", "release27-$marker-b@example.test"];
    $names = [
        $emails[0] => ["hotfix_{$marker}_a", "hotfix_{$marker}_new"],
        $emails[1] => ["hotfix_{$marker}_b"],
    ];

    if ($mode === 'snapshot') {
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        $db->beginTransaction();
        $profile = $db->prepare('SELECT username, profile_published_at AS published, public_profile_updated_at AS edited
            FROM users WHERE email = ?');
        $profile->execute([$emails[0]]);
        $row = $profile->fetch();
        requireFixtureCheck($row !== false && in_array($row['username'], $names[$emails[0]], true));
        $dates = ['profile' => ['published' => $row['published'], 'edited' => $row['edited']]];
        foreach (['lists' => 'HOTFIX_CUSTOM_ID', 'tier_lists' => 'HOTFIX_TIER_ID'] as $table => $variable) {
            $id = getenv($variable);
            requireFixtureCheck(preg_match('/^[1-9][0-9]{0,19}$/D', $id) === 1);
            $statement = $db->prepare("SELECT l.title, l.published_at FROM $table l JOIN users u ON u.id = l.user_id
                WHERE l.id = ? AND u.email = ?");
            $statement->execute([$id, $emails[0]]);
            $list = $statement->fetch();
            requireFixtureCheck($list !== false && str_starts_with($list['title'], "PR27 $marker "));
            $dates[$table] = $list['published_at'];
        }
        $db->commit();
        echo json_encode($dates, JSON_THROW_ON_ERROR);
        exit(0);
    }

    $read = $db->prepare('SELECT id FROM users WHERE email IN (?, ?)');
    if ($mode === 'verify') {
        $read->execute($emails);
        requireFixtureCheck($read->fetchAll() === []);
        echo "Deployed staging checkout, migration ledger through 010, UTC native PDO configuration and unused synthetic identities verified.\n";
        exit(0);
    }
    requireFixtureCheck($mode === 'cleanup');

    // Accountverwijdering is alleen bedoeld voor de twee synthetische accounts van deze run.
    $db->beginTransaction();
    $lock = $db->prepare('SELECT id, email, username FROM users WHERE email IN (?, ?) FOR UPDATE');
    $lock->execute($emails);
    $delete = $db->prepare('DELETE FROM users WHERE id = ? AND email = ?');
    foreach ($lock->fetchAll() as $account) {
        requireFixtureCheck(isset($names[$account['email']]) && ($account['username'] === null
            || in_array($account['username'], $names[$account['email']], true)));
        $delete->execute([$account['id'], $account['email']]);
        requireFixtureCheck($delete->rowCount() === 1);
        foreach (['user_media', 'lists', 'tier_lists'] as $table) {
            $count = $db->prepare("SELECT COUNT(*) FROM $table WHERE user_id = ?");
            $count->execute([$account['id']]);
            requireFixtureCheck((int) $count->fetchColumn() === 0);
        }
    }
    $read->execute($emails);
    requireFixtureCheck($read->fetchAll() === []);
    $db->commit();
    echo "Cleanup verified for synthetic accounts and their owned lists, boards and Library data.\n";
} catch (Throwable) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    fwrite(STDERR, "Staging target, timestamp readback or scoped cleanup verification failed. Inspect private host state.\n");
    exit(1);
}
PHP
