set -euo pipefail
umask 077
release=$1
[[ "$release" == afde8c65e37d7657e825ec10fd47c7cae5034b16 ]]
cd /home/u403470553/myfunlist-stage
test "$(git rev-parse HEAD)" = "$release"
git diff --quiet && git diff --cached --quiet || exit 1
cd backend
php -d display_errors=0 -d log_errors=0 <<'PHP'
<?php

declare(strict_types=1);

use MyFunList\Config;
use MyFunList\Infrastructure\Database;

function assertDiagnostic(bool $valid): void
{
    if (!$valid) throw new RuntimeException();
}

$phase = 'staging target';
try {
    require getcwd() . '/config/environment.php';
    $env = $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV');
    $config = Config::database();
    assertDiagnostic($env === 'production' && $config['database'] !== 'myfunlist_test');
    $db = (new Database())->connect();
    assertDiagnostic($db->query('SELECT DATABASE()')->fetchColumn() === $config['database']);
    $version = $db->query('SELECT VERSION()')->fetchColumn();
    assertDiagnostic(preg_match('/^[0-9]+\.[0-9]+\.[0-9]+/', $version, $match) === 1);
    echo 'Staging database engine: ', str_contains($version, 'MariaDB') ? 'MariaDB ' : 'MySQL ', $match[0], ".\n";

    $phase = 'locating the exact deployed SQL';
    $source = file_get_contents('src/Infrastructure/UserRepository.php');
    assertDiagnostic(preg_match('/UPDATE users SET\R    profile_published_at = .*?\RWHERE id = \?/s', $source, $matches) === 1);
    $statement = $matches[0];
    $phase = 'opening a rollback-only synthetic transaction';
    $db->beginTransaction();
    $nonce = bin2hex(random_bytes(8));
    $db->prepare('INSERT INTO users (email, password_hash) VALUES (?, ?)')
        ->execute(["release26-diag-$nonce@example.test", 'rollback-only-fixture']);
    $id = $db->lastInsertId();
    $fields = ['Synthetic diagnostic', "test26_$nonce", 'Synthetic biography.', null];
    foreach (['private', 'public'] as $visibility) {
        $phase = "preparing $visibility update";
        $query = $db->prepare($statement);
        $phase = "executing $visibility update";
        $query->execute([$visibility, $visibility, ...$fields, ...$fields, $visibility, $id]);
    }
    echo "Deployed SQL prepared and executed with synthetic Private and Public values.\n";
} catch (PDOException $error) {
    $state = $error->errorInfo[0] ?? 'unknown';
    $number = $error->errorInfo[1] ?? 0;
    if (!is_string($state) || !preg_match('/^[0-9A-Z]{5}$/D', $state)) $state = 'unknown';
    printf("Database rejected the deployed statement while %s. SQLSTATE %s, native code %d.\n", $phase, $state, (int) $number);
    if (isset($db, $statement, $visibility, $fields, $id) && in_array((int) $number, [1267, 1270, 1271], true)) {
        preg_match_all('/\(([a-z0-9_]+),(EXPLICIT|IMPLICIT|COERCIBLE|NONE)\)/', (string) ($error->errorInfo[2] ?? ''), $reported);
        echo 'Collations reported by the native driver: ', implode(', ', $reported[1]), ".\n";
        $collations = $db->query("SELECT @@collation_connection AS connection_collation,
            (SELECT collation_name FROM information_schema.columns WHERE table_schema = DATABASE()
             AND table_name = 'users' AND column_name = 'profile_visibility') AS visibility_collation")->fetch();
        foreach ($collations as $part => $value) {
            if (is_string($value) && preg_match('/^[a-z0-9_]+$/D', $value)) echo "$part=$value\n";
        }
        $predicates = [
            'visibility parameter' => ["? = 'public'", $visibility],
            'binary display name' => ['BINARY display_name <=> BINARY ?', $fields[0]],
            'username' => ['username <=> ?', $fields[1]],
            'binary biography' => ['BINARY biography <=> BINARY ?', $fields[2]],
            'avatar URL' => ['avatar_url <=> ?', $fields[3]],
        ];
        foreach ($predicates as $name => [$predicate, $parameter]) {
            try {
                $test = $db->prepare("SELECT $predicate FROM users WHERE id = ?");
                $test->execute([$parameter, $id]);
                $test->fetchColumn();
                echo "Isolated predicate accepted: $name.\n";
            } catch (PDOException $error) {
                echo "Isolated predicate rejected: $name. Native code ", (int) ($error->errorInfo[1] ?? 0), ".\n";
            }
        }
    }
} catch (Throwable) {
    fwrite(STDERR, "Profile diagnostic stopped during $phase. No raw database details were emitted.\n");
    $result = 1;
} finally {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
        echo "Synthetic SQL diagnostic transaction rolled back.\n";
    }
}
exit($result ?? 0);
PHP
