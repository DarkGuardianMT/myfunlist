set -euo pipefail
umask 077
release=$1
marker=$2
mode=$3
[[ "$release" =~ ^[a-f0-9]{40}$ && "$marker" =~ ^[a-f0-9]{16}$ ]]
[[ "$mode" == seed || "$mode" == cleanup ]]
cd /home/u403470553/myfunlist-stage
test "$(git rev-parse HEAD)" = "$release"
git diff --quiet && git diff --cached --quiet || exit 1
cd backend
export RELEASE_FIXTURE_MARKER="$marker" RELEASE_FIXTURE_MODE="$mode"
php -d display_errors=0 -d log_errors=0 <<'PHP'
<?php

declare(strict_types=1);

use MyFunList\Config;
use MyFunList\Infrastructure\Database;

function fixtureCheck(bool $valid): void
{
    if (!$valid) throw new RuntimeException();
}

try {
    require getcwd() . '/config/environment.php';
    $env = $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV');
    $config = Config::database();
    $marker = getenv('RELEASE_FIXTURE_MARKER');
    fixtureCheck($env === 'production' && $config['database'] !== 'myfunlist_test' && preg_match('/^[a-f0-9]{16}$/D', $marker) === 1);
    $db = (new Database())->connect();
    fixtureCheck($db->query('SELECT DATABASE()')->fetchColumn() === $config['database']
        && (int) $db->query("SELECT COUNT(*) FROM schema_migrations WHERE version = '010_add_community_discovery'")->fetchColumn() === 1);
    $emails = ["release26-$marker-a@example.test", "release26-$marker-b@example.test"];
    $subject = "release26-$marker";
    $title = "Synthetic Community fixture $marker";
    $accounts = $db->prepare('SELECT id, email, username FROM users WHERE email IN (?, ?) FOR UPDATE');
    $media = $db->prepare("SELECT id, title FROM media WHERE source = 'google-books' AND media_type = 'book' AND source_id = ? FOR UPDATE");
    $db->beginTransaction();
    $accounts->execute($emails);
    $owners = $accounts->fetchAll();
    $media->execute([$subject]);
    $book = $media->fetch();
    if (getenv('RELEASE_FIXTURE_MODE') === 'seed') {
        fixtureCheck($owners === [] && $book === false);
        $db->prepare("INSERT INTO media (source, media_type, source_id, title, metadata)
            VALUES ('google-books', 'book', ?, ?, '{}')")->execute([$subject, $title]);
        $db->commit();
        echo "Isolated fixture identities and one stored synthetic catalogue item verified.\n";
        exit(0);
    }

    $permitted = [
        $emails[0] => ["mfl26_{$marker}_a", "mfl26_{$marker}_new"],
        $emails[1] => ["mfl26_{$marker}_b"],
    ];
    $delete = $db->prepare('DELETE FROM users WHERE id = ? AND email = ?');
    foreach ($owners as $owner) {
        fixtureCheck(isset($permitted[$owner['email']]) && ($owner['username'] === null
            || in_array($owner['username'], $permitted[$owner['email']], true)));
        $delete->execute([$owner['id'], $owner['email']]);
        fixtureCheck($delete->rowCount() === 1);
        foreach (['user_media', 'lists', 'tier_lists'] as $table) {
            $count = $db->prepare("SELECT COUNT(*) FROM $table WHERE user_id = ?");
            $count->execute([$owner['id']]);
            fixtureCheck((int) $count->fetchColumn() === 0);
        }
    }
    if ($book !== false) {
        fixtureCheck($book['title'] === $title);
        $deleteBook = $db->prepare("DELETE FROM media WHERE id = ? AND source = 'google-books' AND media_type = 'book' AND source_id = ?");
        $deleteBook->execute([$book['id'], $subject]);
        fixtureCheck($deleteBook->rowCount() === 1);
    }
    $accounts->execute($emails);
    $media->execute([$subject]);
    fixtureCheck($accounts->fetchAll() === [] && $media->fetch() === false);
    $db->commit();
    echo "Cleanup verified for synthetic accounts, owned Library entries, both list types and the stored catalogue fixture.\n";
} catch (Throwable) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    fwrite(STDERR, "Staging fixture verification failed. Inspect the scoped fixture state privately.\n");
    exit(1);
}
PHP
