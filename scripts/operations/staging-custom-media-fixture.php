<?php

declare(strict_types=1);

use MyFunList\Domain\MediaRules;
use MyFunList\Infrastructure\Database;

try {
    require getcwd() . '/config/environment.php';
    $phase = $argv[1] ?? '';
    $fixture = json_decode(stream_get_contents(STDIN, 4096), true, 32, JSON_THROW_ON_ERROR);
    if (!in_array($phase, ['prepare', 'cleanup'], true)
        || !preg_match('/^release007-[a-f0-9]{32}@example\.invalid$/D', $fixture['email'] ?? '')
        || !preg_match('/^[a-f0-9]{64}$/D', $fixture['password'] ?? '')
        || ($_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV')) !== 'production'
        || ($_ENV['TIER_LISTS_ENABLED'] ?? $_SERVER['TIER_LISTS_ENABLED'] ?? getenv('TIER_LISTS_ENABLED')) !== 'true') {
        throw new RuntimeException();
    }
    $db = (new Database())->connect();
    if ($db->query("SELECT version FROM schema_migrations WHERE version = '007_add_tier_list_custom_media'")->fetchColumn() === false) {
        throw new RuntimeException();
    }
    $email = $fixture['email'];
    if ($phase === 'prepare') {
        $existing = $db->prepare('SELECT id FROM users WHERE email = ?');
        $existing->execute([$email]);
        if ($existing->fetchColumn() !== false) throw new RuntimeException();
        $catalogue = $db->query("SELECT source, media_type AS mediaType, source_id AS sourceId
            FROM media WHERE source IN ('tmdb','rawg','google-books')
            ORDER BY FIELD(source, 'tmdb','rawg','google-books'), id LIMIT 100");
        foreach ($catalogue as $identity) {
            if (MediaRules::supports($identity['source'], $identity['mediaType'])
                && MediaRules::isValidSourceId($identity['source'], $identity['sourceId'])) {
                echo json_encode($identity, JSON_THROW_ON_ERROR);
                exit(0);
            }
        }
        throw new RuntimeException();
    }

    $db->beginTransaction();
    $find = $db->prepare('SELECT id, password_hash FROM users WHERE email = ? FOR UPDATE');
    $find->execute([$email]);
    $user = $find->fetch();
    if ($user === false) {
        $db->rollBack();
        echo "The reserved synthetic account was absent.\n";
        exit(0);
    }
    if (!password_verify($fixture['password'], $user['password_hash'])) throw new RuntimeException();
    $boards = $db->prepare('SELECT id FROM tier_lists WHERE user_id = ?');
    $boards->execute([$user['id']]);
    $boardIds = $boards->fetchAll(PDO::FETCH_COLUMN);
    $remove = $db->prepare('DELETE FROM users WHERE id = ? AND email = ?');
    $remove->execute([$user['id'], $email]);
    if ($remove->rowCount() !== 1) throw new RuntimeException();
    foreach (['users' => 'id', 'user_media' => 'user_id', 'tier_lists' => 'user_id'] as $table => $column) {
        $left = $db->prepare("SELECT COUNT(*) FROM `$table` WHERE `$column` = ?");
        $left->execute([$user['id']]);
        if ((int) $left->fetchColumn() !== 0) throw new RuntimeException();
    }
    foreach (['tier_list_tiers', 'tier_list_items'] as $table) {
        $left = $db->prepare("SELECT COUNT(*) FROM `$table` WHERE list_id = ?");
        foreach ($boardIds as $boardId) {
            $left->execute([$boardId]);
            if ((int) $left->fetchColumn() !== 0) throw new RuntimeException();
        }
    }
    $db->commit();
    echo "Synthetic account, Library entry, board and placement cleanup verified.\n";
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    fwrite(STDERR, "Staging fixture preparation or cleanup could not be verified.\n");
    exit(1);
}
