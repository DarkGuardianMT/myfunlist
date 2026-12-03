<?php

declare(strict_types=1);

use MyFunList\Auth\PublicProfileService;
use MyFunList\Infrastructure\Database;

function checkPublicProfiles(
    PDO $database,
    ListsHttpClient $owner,
    ListsHttpClient $other,
    ListsHttpClient $guest,
    array $ids,
    array $tokens,
    string $suffix,
    string $listId,
    array $board,
    string $bookEntry,
): void {
    [$ownerToken, $otherToken] = $tokens;
    $profile = '/api/v1/profile';
    $preview = $profile . '/preview';
    $username = 'reader_' . $suffix;
    $public = '/api/v1/public-profiles/' . $username;
    $availability = $profile . '/username-availability?username=';
    $initial = ['username' => null, 'biography' => null, 'avatarUrl' => null, 'visibility' => 'private'];
    $settings = ['displayName' => '  Reader  ', 'username' => strtoupper($username), 'biography' => "Café 📚\r\n<strong>Plain text</strong>",
        'avatarUrl' => 'https://images.example.test/avatar.jpg', 'visibility' => 'private'];
    $save = static fn (array $changes = []): array => $owner->request('PATCH', $profile, array_replace($settings, $changes), $ownerToken);
    $read = static fn (string $query = ''): array => $guest->request('GET', $public . $query);
    $dates = static function () use ($database, $ids): array {
        $statement = $database->prepare('SELECT profile_published_at AS published, public_profile_updated_at AS edited FROM users WHERE id = ?');
        $statement->execute([$ids[0]]);
        return $statement->fetch();
    };
    $privateDates = ['published' => null, 'edited' => null];
    verifyLists($owner->request('GET', $profile)['json']['data']['publicProfile'] === $initial
        && $guest->request('GET', $preview)['status'] === 401
        && $guest->request('GET', $availability . $username)['status'] === 401,
        'New profiles must be Private and owner-only settings, previews and availability must require a session.');
    verifyLists($guest->request('PATCH', $profile, $settings)['status'] === 401
        && $owner->request('PATCH', $profile, $settings)['status'] === 403
        && $owner->request('PATCH', $profile, $settings, $otherToken)['status'] === 403
        && $other->request('PATCH', $profile, $settings + ['userId' => $ids[0]], $otherToken)['status'] === 422,
        'Profile settings writes must derive ownership from the session and require its CSRF token.');
    foreach (['ab', str_repeat('x', 31), 'niño', 'bad-name', ' bad', 'Admin', 'Administrator', 'Support', 'System', 'MyFunList'] as $invalid) {
        verifyLists($save(['username' => $invalid])['status'] === 422
            && $owner->request('GET', $availability . rawurlencode($invalid))['status'] === 422,
            'Invalid and reserved usernames must be rejected in checks and saves.');
    }
    foreach (['http://example.test/a', 'javascript:alert(1)', 'data:image/png,invalid',
        'https://user:pass@example.test/a', 'https://@example.test/a', 'https://127.0.0.1/a',
        'https://[::1]/a', 'https://0x7f.1/a', 'https://localhost./a', 'https://a.localhost/a',
        'https://printer.home.arpa/a', 'https://machine/a', 'https://machine.internal/a', 'https://example.test\\private'] as $invalid) {
        verifyLists(isset($save(['avatarUrl' => $invalid])['json']['error']['fields']['avatarUrl']), 'Unsafe avatar URL was accepted.');
    }
    verifyLists($save(['username' => null, 'visibility' => 'public'])['status'] === 422
        && $save(['visibility' => 'unlisted'])['status'] === 422
        && $save(['biography' => str_repeat('📚', 501)])['status'] === 422
        && $save(['biography' => str_repeat('📚', 500)])['status'] === 200,
        'Public profiles need a username and biographies are limited to 500 Unicode characters.');
    $private = $save();
    verifyLists($private['status'] === 200 && $private['json']['data']['publicProfile']['username'] === $username,
        'A username must be stored in lowercase.');
    verifyLists($dates() === $privateDates, 'Private profile saves must leave both publication timestamps unset.');
    $missing = $guest->request('GET', '/api/v1/public-profiles/absent_' . $suffix);
    $hidden = $read();
    verifyLists($hidden['status'] === 404 && $hidden['json'] === $missing['json']
        && in_array('Cache-Control: private, no-store', $hidden['headers'], true),
        'A Private profile and a missing profile must have identical uncached errors.');
    verifyLists($owner->request('GET', $availability . strtoupper($username))['json']['data'] === ['username' => $username, 'available' => true]
        && $other->request('GET', $availability . $username)['json']['data']['available'] === false
        && $other->request('PATCH', $profile, $settings, $otherToken)['status'] === 409
        && $other->request('GET', $profile)['json']['data']['publicProfile'] === $initial,
        'Username checks must recognize the current owner and a duplicate claim must leave all other fields intact.');

    $listSharing = '/api/v1/list-sharing/lists/' . $listId;
    $tierSharing = '/api/v1/list-sharing/tier-lists/' . $board['id'];
    $newList = static fn (string $title): string => $owner->request('POST', '/api/v1/lists',
        ['title' => $title, 'description' => str_repeat('á', 181)], $ownerToken)['json']['data']['id'];
    $share = static fn (string $path, string $visibility, bool $replace = false): ?string =>
        $owner->request('PUT', $path, ['visibility' => $visibility, 'replaceLink' => $replace], $ownerToken)['json']['data']['shareToken'];
    $unlistedId = $newList('Unlisted fixture');
    $unlistedToken = $share('/api/v1/list-sharing/lists/' . $unlistedId, 'unlisted');
    $artList = $newList('Public artwork fixture');
    $owner->request('POST', '/api/v1/lists/' . $artList . '/items', ['userMediaId' => $bookEntry], $ownerToken);
    $customToken = $share('/api/v1/list-sharing/lists/' . $artList, 'public');
    $tierToken = $share($tierSharing, 'public');
    $previewData = $owner->request('GET', $preview . '?userId=' . $ids[1])['json']['data'];
    verifyLists($previewData['profile']['username'] === $username && $previewData['counts'] === ['lists' => 1, 'tier-lists' => 1]
        && $other->request('GET', $preview . '?userId=' . $ids[0])['json']['data']['counts'] === ['lists' => 0, 'tier-lists' => 0]
        && $read()['status'] === 404, 'The preview must show only the session owner and their Public lists without publishing.');
    verifyLists($save(['visibility' => 'public'])['status'] === 200, 'Publishing a valid profile must succeed.');
    $publication = $dates();
    verifyLists(is_string($publication['published']) && $publication['edited'] === $publication['published']
        && $save(['visibility' => 'public'])['status'] === 200 && $dates() === $publication,
        'Publishing must set both timestamps and an identical Public save must preserve them.');
    $response = $read();
    $data = $response['json']['data'];
    verifyLists($response['status'] === 200 && array_keys($data) === ['profile', 'counts', 'tierListsEnabled', 'items', 'nextCursor']
        && $data['profile'] === ['username' => $username, 'displayName' => 'Reader', 'biography' => "Café 📚\n<strong>Plain text</strong>",
            'avatarUrl' => 'https://images.example.test/avatar.jpg']
        && $data['counts'] === ['lists' => 1, 'tier-lists' => 1]
        && in_array('Cache-Control: private, no-store', $response['headers'], true)
        && !array_filter($response['headers'], static fn (string $header): bool => stripos($header, 'Set-Cookie:') === 0),
        'Anonymous reads must use an explicit public profile projection without sessions or caching.');
    $custom = $data['items'][0];
    verifyLists(array_keys($custom) === ['title', 'description', 'itemCount', 'shareToken', 'artwork', 'tierColors']
        && $custom['title'] === 'Public artwork fixture' && $custom['description'] === str_repeat('á', 180) . '…'
        && $custom['itemCount'] === 1 && $custom['shareToken'] === $customToken
        && count($custom['artwork']) === 1 && array_keys($custom['artwork'][0]) === ['artworkImage', 'mediaType', 'title', 'source']
        && !str_contains($response['body'], $unlistedToken)
        && $owner->request('GET', $listSharing)['json']['data']['visibility'] === 'private',
        'Custom List previews must omit private data and publishing a profile must not publish other lists.');
    $tier = $read('?kind=tier-lists')['json']['data']['items'][0];
    verifyLists($tier['shareToken'] === $tierToken && $tier['itemCount'] === 3 && $tier['tierColors'][0] === 'Lime'
        && in_array('https://images.example.test/ranked.jpg', array_column($tier['artwork'], 'artworkImage'), true),
        'Tier List previews must include ranked/custom artwork, colors and Unranked in the item count.');
    $disabled = (new PublicProfileService(new Database(), false))->show($username, ['kind' => 'tier-lists']);
    verifyLists($disabled['counts']['tier-lists'] === 0 && $disabled['items'] === [] && !$disabled['tierListsEnabled'],
        'The backend Tier Lists feature gate must hide counts and content.');

    $changes = ['visibility' => 'public'];
    foreach (['biography' => "CAFÉ 📚\n<strong>Plain text</strong>", 'avatarUrl' => 'https://images.example.test/Avatar.jpg'] as $field => $value) {
        $changes[$field] = $value;
        $previousEdit = $dates()['edited'];
        $edited = $save($changes);
        $after = $dates();
        verifyLists($edited['status'] === 200 && $edited['json']['data']['publicProfile'][$field] === $value
            && $after['published'] === $publication['published'] && $after['edited'] > $previousEdit,
            "Changing a Public profile's $field must advance only its edit timestamp.");
    }
    $previousEdit = $dates()['edited'];
    $legacy = static fn (?string $name): array => $owner->request('PATCH', $profile, ['displayName' => $name], $ownerToken);
    verifyLists($legacy('reader')['status'] === 200 && $read()['json']['data']['profile']['displayName'] === 'reader'
        && $dates()['published'] === $publication['published'] && $dates()['edited'] > $previousEdit,
        'A case-only legacy display name change must update the public profile and its edit timestamp.');
    $afterLegacy = $dates();
    verifyLists($legacy('reader')['status'] === 200 && $dates() === $afterLegacy
        && $legacy(null)['status'] === 200 && $dates()['published'] === $publication['published']
        && $dates()['edited'] > $afterLegacy['edited'], 'Legacy display name updates must distinguish no-ops from clearing a value.');

    $replacement = $share('/api/v1/list-sharing/lists/' . $artList, 'public', true);
    verifyLists($replacement !== $customToken && $read()['json']['data']['items'][0]['shareToken'] === $replacement
        && $guest->request('GET', '/api/v1/shared/lists', shareToken: $customToken)['status'] === 404,
        'A new profile read must use the replacement token.');
    $artUnlisted = $share('/api/v1/list-sharing/lists/' . $artList, 'unlisted');
    $share($tierSharing, 'private');
    verifyLists($read()['json']['data']['counts'] === ['lists' => 0, 'tier-lists' => 0]
        && $read('?kind=tier-lists')['json']['data']['items'] === []
        && $guest->request('GET', '/api/v1/shared/lists', shareToken: $artUnlisted)['status'] === 200
        && $guest->request('GET', '/api/v1/shared/tier-lists', shareToken: $tierToken)['status'] === 404,
        'Making Public lists Unlisted or Private must immediately remove them from profiles and keep the sharing rules.');
    $customToken = $share('/api/v1/list-sharing/lists/' . $artList, 'public');
    verifyLists($save()['status'] === 200 && $dates() === $privateDates && $read()['json'] === $missing['json']
        && $guest->request('GET', '/api/v1/shared/lists', shareToken: $customToken)['status'] === 200
        && $guest->request('GET', '/api/v1/shared/lists', shareToken: $unlistedToken)['status'] === 200,
        'A profile becoming Private must preserve Public and Unlisted sharing links.');
    $renamed = 'renamed_' . $suffix;
    verifyLists($save(['username' => $renamed, 'visibility' => 'public'])['status'] === 200
        && $dates()['published'] > $publication['published'] && $dates()['edited'] === $dates()['published']
        && $read()['json'] === $missing['json']
        && $guest->request('GET', '/api/v1/public-profiles/' . strtoupper($renamed))['status'] === 200,
        'Changing a username must invalidate the previous URL and expose the new address.');
    $renamedPath = '/api/v1/public-profiles/' . $renamed;
    verifyLists($owner->request('DELETE', '/api/v1/lists/' . $artList, token: $ownerToken)['status'] === 204
        && $guest->request('GET', $renamedPath)['json']['data']['items'] === [],
        'A deleted Public list must disappear from the profile.');
    $owner->request('DELETE', '/api/v1/lists/' . $unlistedId, token: $ownerToken);

    $insertList = $database->prepare("INSERT INTO lists (user_id, title, visibility, share_token) VALUES (?, ?, 'public', ?)");
    $paged = [];
    for ($index = 0; $index < 13; $index++) {
        $insertList->execute([$ids[0], 'Pagination fixture ' . $index, bin2hex(random_bytes(32))]);
        $paged[] = $database->lastInsertId();
    }
    $first = $guest->request('GET', $renamedPath)['json']['data'];
    $second = $guest->request('GET', $renamedPath . '?after=' . $first['nextCursor'])['json']['data'];
    verifyLists(count($first['items']) === 12 && $first['counts']['lists'] === 13
        && count($second['items']) === 1 && $second['items'][0]['title'] === 'Pagination fixture 0'
        && $second['nextCursor'] === null && $guest->request('GET', $renamedPath . '?after=invalid')['status'] === 422,
        'Public profile collections must page over a bounded, stable order.');
    $deleteList = $database->prepare('DELETE FROM lists WHERE id = ?');
    foreach ($paged as $id) $deleteList->execute([$id]);

    verifyConcurrentProfileClaims($ids, 'race_' . $suffix);
    $save(['displayName' => null, 'username' => null, 'biography' => null, 'avatarUrl' => null]);
    $other->request('PATCH', $profile, ['displayName' => null] + $initial, $otherToken);

    $policy = 'public_profile_ip';
    $limits = require dirname(__DIR__, 2) . '/config/rate_limits.php';
    try {
        // Ook over een venstergrens moet deze geïsoleerde limiettest een 429 zien.
        for ($attempt = 0; $attempt < 2 * $limits[$policy]['limit'] + 1; $attempt++) {
            $response = $read();
            if ($response['status'] === 429) break;
        }
        verifyLists($response['status'] === 429 && $response['json']['error']['code'] === 'rate_limited'
            && in_array('Cache-Control: private, no-store', $response['headers'], true)
            && array_filter($response['headers'], static fn (string $header): bool => str_starts_with($header, 'Retry-After: ')),
            'Anonymous profile reads must enforce the IP limit with a retry interval and no-store.');
    } finally {
        // De coverfixtures draaien direct daarna op hetzelfde wegwerp-IP.
        $database->prepare('DELETE FROM rate_limit_counters WHERE policy = ?')->execute([$policy]);
    }
}

function verifyConcurrentProfileClaims(array $ids, string $username): void
{
    $workers = [];
    try {
        foreach ($ids as $index => $id) {
            $process = proc_open(
                [PHP_BINARY, __DIR__ . '/profile_username_worker.php', $id, $index ? $username : strtoupper($username)],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes,
            );
            verifyLists(is_resource($process), 'Could not start a username claim worker.');
            $workers[] = [$process, $pipes];
        }
        foreach ($workers as [, $pipes]) {
            verifyLists(trim(fgets($pipes[1]) ?: '') === 'ready', 'Username claim worker did not reach the barrier.');
        }
        foreach ($workers as [, $pipes]) fwrite($pipes[0], "go\n");
        $outcomes = [];
        foreach ($workers as [, $pipes]) $outcomes[] = trim(fgets($pipes[1]) ?: '');
        sort($outcomes);
        verifyLists($outcomes === ['conflict', 'saved'], 'Concurrent case-equivalent username claims must produce one winner and one conflict.');
    } finally {
        foreach ($workers as [$process, $pipes]) {
            foreach ($pipes as $pipe) fclose($pipe);
            proc_close($process);
        }
    }
}
