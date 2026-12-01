set -euo pipefail
umask 077
release=$1
marker=$2
mode=$3
suffix=${4:-}
visibility=${5:-}
[[ "$release" =~ ^[a-f0-9]{40}$ && "$marker" =~ ^[a-f0-9]{16}$ ]]
[[ "$mode" == seed || "$mode" == cleanup || "$mode" == profile || "$mode" == share ]]
if [[ "$mode" == profile ]]; then
  [[ "$suffix" =~ ^(a|new|b)$ && "$visibility" =~ ^(public|private)$ ]]
fi
if [[ "$mode" == share ]]; then
  kind=$4; list_id=$5; visibility=$6; replace=$7; suffix=$8
  [[ "$kind" =~ ^(lists|tier-lists)$ && "$list_id" =~ ^[1-9][0-9]{0,19}$ && "$visibility" =~ ^(public|unlisted|private)$ ]]
  [[ "$replace" =~ ^[01]$ && "$suffix" =~ ^[ab]$ ]]
  export RELEASE_FIXTURE_KIND="$kind" RELEASE_FIXTURE_ID="$list_id" RELEASE_FIXTURE_REPLACE="$replace"
fi
cd /home/u403470553/myfunlist-stage
test "$(git rev-parse HEAD)" = "$release"
git diff --quiet && git diff --cached --quiet || exit 1
cd backend
export RELEASE_FIXTURE_MARKER="$marker" RELEASE_FIXTURE_MODE="$mode"
export RELEASE_FIXTURE_SUFFIX="$suffix" RELEASE_FIXTURE_VISIBILITY="$visibility"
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
    if (getenv('RELEASE_FIXTURE_MODE') === 'profile') {
        $suffix = getenv('RELEASE_FIXTURE_SUFFIX');
        $visibility = getenv('RELEASE_FIXTURE_VISIBILITY');
        fixtureCheck(in_array($suffix, ['a', 'new', 'b'], true) && in_array($visibility, ['public', 'private'], true));
        $email = $suffix === 'b' ? $emails[1] : $emails[0];
        $allowed = $suffix === 'b' ? ["mfl26_{$marker}_b"] : ["mfl26_{$marker}_a", "mfl26_{$marker}_new"];
        $db->beginTransaction();
        $read = $db->prepare('SELECT id, username, profile_published_at FROM users WHERE email = ? FOR UPDATE');
        $read->execute([$email]);
        $fixture = $read->fetch();
        fixtureCheck($fixture !== false && ($fixture['username'] === null || in_array($fixture['username'], $allowed, true)));
        $now = $visibility === 'public' ? $db->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn() : null;
        $date = $now === null ? null : ($fixture['profile_published_at'] ?? $now);
        $write = $db->prepare('UPDATE users SET username = ?, display_name = ?, biography = ?, avatar_url = NULL,
            profile_visibility = ?, profile_published_at = ?, public_profile_updated_at = ? WHERE id = ? AND email = ?');
        $write->execute(["mfl26_{$marker}_$suffix", "Community $marker $suffix", 'Synthetic Community biography.',
            $visibility, $date, $now, $fixture['id'], $email]);
        $read->execute([$email]);
        fixtureCheck($read->fetch()['username'] === "mfl26_{$marker}_$suffix");
        $db->commit();
        exit(0);
    }
    if (getenv('RELEASE_FIXTURE_MODE') === 'share') {
        $type = getenv('RELEASE_FIXTURE_KIND');
        $id = getenv('RELEASE_FIXTURE_ID');
        $visibility = getenv('RELEASE_FIXTURE_VISIBILITY');
        $suffix = getenv('RELEASE_FIXTURE_SUFFIX');
        $replace = getenv('RELEASE_FIXTURE_REPLACE');
        fixtureCheck(in_array($type, ['lists', 'tier-lists'], true) && preg_match('/^[1-9][0-9]{0,19}$/D', $id) === 1
            && in_array($visibility, ['private', 'unlisted', 'public'], true) && in_array($suffix, ['a', 'b'], true)
            && in_array($replace, ['0', '1'], true));
        $table = $type === 'lists' ? 'lists' : 'tier_lists';
        $email = $suffix === 'b' ? $emails[1] : $emails[0];
        $db->beginTransaction();
        $read = $db->prepare("SELECT l.title, l.visibility, l.share_token, l.published_at, l.user_id FROM $table l
            JOIN users u ON u.id = l.user_id WHERE l.id = ? AND u.email = ? FOR UPDATE");
        $read->execute([$id, $email]);
        $fixture = $read->fetch();
        fixtureCheck($fixture !== false && str_starts_with($fixture['title'], "Community $marker "));
        $token = $fixture['share_token'];
        if ($visibility !== $fixture['visibility'] || $replace === '1') {
            $token = $visibility === 'private' ? null : bin2hex(random_bytes(32));
            $date = $visibility === 'public'
                ? ($fixture['published_at'] ?? $db->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn()) : null;
            $write = $db->prepare("UPDATE $table SET visibility = ?, share_token = ?, published_at = ?,
                updated_at = updated_at WHERE id = ? AND user_id = ?");
            $write->execute([$visibility, $token, $date, $id, $fixture['user_id']]);
            fixtureCheck($write->rowCount() === 1);
        }
        $db->commit();
        echo $token ?? '';
        exit(0);
    }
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
