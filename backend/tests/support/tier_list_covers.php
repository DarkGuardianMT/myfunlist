<?php

declare(strict_types=1);

function coverPng(int $width = 960, int $height = 540, int $filter = 0, bool $trailingDeflate = false): string
{
    $chunk = static fn (string $type, string $data): string =>
        pack('N', strlen($data)) . $type . $data . hash('crc32b', $type . $data, true);
    $pixels = gzcompress(str_repeat(chr($filter) . str_repeat("\x22", $width * 3), $height));
    return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
        . $chunk('IDAT', $pixels . ($trailingDeflate ? $pixels : '')) . $chunk('IEND', '');
}

function checkTierListCovers(PDO $database, ListsHttpClient $a, ListsHttpClient $b, ListsHttpClient $guest,
    string $aToken, string $bToken, string $email, string $password, string $suffix, string $baseUrl): void
{
    $root = '/api/v1/tier-lists';
    $created = $a->request('POST', $root, ['title' => 'Cover verification'], $aToken);
    $board = $created['json']['data'];
    verifyLists($created['status'] === 201 && $board['coverId'] === null, 'Creating a board must start without a cover.');
    $path = $root . '/' . $board['id'];
    $upload = $path . '/cover';
    $png = coverPng();
    $revision = $board['revision'];
    verifyLists($guest->request('PUT', $upload, $png, coverRevision: $revision)['status'] === 401
        && $a->request('PUT', $upload, $png, coverRevision: $revision)['status'] === 403
        && $b->request('PUT', $upload, $png, $bToken, coverRevision: $revision)['status'] === 404,
        'An upload requires an authenticated owner and current CSRF token.');
    foreach ([
        ['GIF89a', 422], [coverPng(959), 422], [coverPng(960, 540, 5), 422], [coverPng(trailingDeflate: true), 422],
        [substr($png, 0, -1), 422], [substr($png, 0, -1) . "\x00", 422],
        [$png . 'extra', 422], [str_repeat('x', 1048577), 413],
    ] as [$bad, $status]) {
        verifyLists($a->request('PUT', $upload, $bad, $aToken, coverRevision: $revision)['status'] === $status,
            'Invalid, incomplete, oversized or non-PNG bytes must be rejected.');
    }
    verifyLists($a->request('PUT', $upload, $png, $aToken, coverRevision: $revision, imageType: 'image/gif')['status'] === 415
        && $a->request('GET', $path)['json']['data'] === $board, 'Failed uploads must leave the saved board intact.');

    $saved = $a->request('PUT', $upload, $png, $aToken, coverRevision: $revision);
    verifyLists($saved['status'] === 200 && in_array('X-Fixture-Session-Released: yes', $saved['headers'], true),
        'A valid owner upload must release the session and succeed.');
    $coverId = $saved['json']['data']['coverId'];
    $ownedPng = "$upload/$coverId";
    $sharedPng = '/api/v1/shared/tier-lists/cover/' . $coverId;
    $image = $a->request('GET', $ownedPng);
    verifyLists(preg_match('/^[a-f0-9]{32}$/D', $coverId) === 1
        && $image['status'] === 200 && $image['body'] === $png
        && in_array('X-Content-Type-Options: nosniff', $image['headers'], true)
        && in_array('Cache-Control: private, no-store', $image['headers'], true)
        && $a->request('GET', $root)['json']['data']['boards'][0]['coverId'] === $coverId
        && $a->request('GET', $path)['json']['data']['coverId'] === $coverId,
        'Owner reads must project the reference and deliver its exact PNG with image-only headers.');
    verifyLists($guest->request('GET', $ownedPng)['status'] === 401
        && $b->request('GET', $ownedPng)['status'] === 404
        && $guest->request('GET', $sharedPng)['status'] === 404
        && $guest->request('GET', $sharedPng, shareToken: str_repeat('f', 64))['status'] === 404,
        'Private PNGs must be inaccessible without the owner session.');

    $fresh = new ListsHttpClient($baseUrl);
    $login = static fn (): array => $fresh->request('POST', '/api/v1/auth/login', ['email' => $email, 'password' => $password], token($fresh));
    verifyLists($login()['status'] === 200 && $fresh->request('GET', $ownedPng)['body'] === $png
        && $fresh->request('POST', '/api/v1/auth/logout', token: token($fresh))['status'] === 204
        && $fresh->request('GET', $ownedPng)['status'] === 401
        && $login()['status'] === 200 && $fresh->request('GET', $ownedPng)['body'] === $png,
        'Cover access must persist across sessions and require sign-in after logout.');

    $saveBody = array_intersect_key($board, array_flip(['title', 'description', 'allowedTypes', 'revision', 'tiers', 'unranked']));
    $saveBody['description'] = 'Description-only change';
    $same = $a->request('PUT', $path, $saveBody, $aToken)['json']['data'];
    verifyLists($same['revision'] === $revision + 1 && $same['coverId'] === $coverId
        && $a->request('GET', $ownedPng)['body'] === $png
        && $a->request('PUT', $upload, $png, $aToken, coverRevision: $revision)['status'] === 409,
        'An unchanged ranking must retain its cover, and an older upload must fail after a newer save.');
    $saveBody['revision'] = $same['revision'];
    $saveBody['tiers'][0]['name'] = 'Hall of fame';
    $next = $a->request('PUT', $path, $saveBody, $aToken)['json']['data'];
    verifyLists($next['coverId'] === null && $a->request('GET', $ownedPng)['status'] === 404
        && (int) $database->query('SELECT COUNT(*) FROM tier_list_covers')->fetchColumn() === 0,
        'A changed ranking must remove the previous image and reference immediately.');
    $replacement = $a->request('PUT', $upload, $png, $aToken, coverRevision: $next['revision'])['json']['data']['coverId'];
    verifyLists($replacement !== $coverId
        && $a->request('PUT', $upload, $png, $aToken, coverRevision: $next['revision'])['json']['data']['coverId'] === $replacement,
        'A new revision must get a new reference and duplicate uploads must be idempotent.');

    $sharedPng = '/api/v1/shared/tier-lists/cover/' . $replacement;
    $settings = '/api/v1/list-sharing/tier-lists/' . $board['id'];
    $share = static function (string $visibility, bool $replace = false) use ($a, $settings, $aToken): ?string {
        $response = $a->request('PUT', $settings, ['visibility' => $visibility, 'replaceLink' => $replace], $aToken);
        verifyLists($response['status'] === 200, 'Could not change the cover fixture sharing setting.');
        return $response['json']['data']['shareToken'];
    };
    $read = static fn (?string $token): array => $guest->request('GET', $sharedPng, shareToken: $token);
    $profile = ['displayName' => null, 'username' => 'covers_' . $suffix, 'biography' => null,
        'avatarUrl' => null, 'visibility' => 'public'];
    verifyLists($a->request('PATCH', '/api/v1/profile', $profile, $aToken)['status'] === 200, 'Could not publish the cover fixture profile.');
    $profilePath = '/api/v1/public-profiles/' . $profile['username'] . '?kind=tier-lists';
    $communityPath = '/api/v1/community?kind=tier-lists&q=Cover%20verification';
    $discover = static function (string $path) use ($guest): array {
        $response = $guest->request('GET', $path);
        $items = $response['json']['data']['items'] ?? null;
        verifyLists($response['status'] === 200 && is_array($items),
            'Cover discovery must return items, received HTTP ' . $response['status'] . '.');
        return array_column($items, 'coverId');
    };
    $unlisted = $share('unlisted');
    $shared = $guest->request('GET', '/api/v1/shared/tier-lists', shareToken: $unlisted);
    verifyLists($read($unlisted)['body'] === $png && $shared['json']['data']['coverId'] === $replacement
        && !in_array($replacement, $discover($profilePath), true) && !in_array($replacement, $discover($communityPath), true),
        'An Unlisted cover must work through its token and stay out of public discovery.');
    $public = $share('public');
    verifyLists($read($unlisted)['status'] === 404 && $read($public)['body'] === $png
        && in_array($replacement, $discover($profilePath), true) && in_array($replacement, $discover($communityPath), true),
        'Publishing must expose only the reference in discovery and revoke the former Unlisted token.');
    $rotated = $share('public', true);
    verifyLists($read($public)['status'] === 404 && $read($rotated)['body'] === $png, 'Token rotation must revoke old cover access.');
    $privateProfile = array_replace($profile, ['visibility' => 'private', 'username' => null]);
    verifyLists($a->request('PATCH', '/api/v1/profile', $privateProfile, $aToken)['status'] === 200
        && $read($rotated)['body'] === $png && $guest->request('GET', $profilePath)['status'] === 404
        && !in_array($replacement, $discover($communityPath), true), 'Profile privacy must preserve current anonymous share links.');
    checkCoverDownloadLimit($database, static fn (): array => $read($rotated),
        static fn (): array => $a->request('GET', "$upload/$replacement"), $png);
    verifyLists($share('private') === null && $read($rotated)['status'] === 404
        && $a->request('GET', "$upload/$replacement")['body'] === $png, 'Private visibility must revoke guest access while preserving the owner cover.');
    $finalToken = $share('unlisted');
    verifyLists($a->request('DELETE', $path, ['revision' => $next['revision']], $aToken)['status'] === 204
        && $read($finalToken)['status'] === 404 && $a->request('GET', "$upload/$replacement")['status'] === 404
        && (int) $database->query('SELECT COUNT(*) FROM tier_list_covers')->fetchColumn() === 0,
        'Board deletion must cascade through metadata and PNG bytes and revoke the token.');
}

function checkCoverDownloadLimit(PDO $database, Closure $shared, Closure $owned, string $png): void
{
    $policy = 'tier_list_cover_download_ip';
    $policies = require dirname(__DIR__, 2) . '/config/rate_limits.php';
    try {
        verifyLists($owned()['body'] === $png && $shared()['body'] === $png,
            'Both cover routes must deliver the PNG before exhaustion.');
        // Het dubbele vensterbudget houdt de test geldig als de minuutgrens tijdens de requests verandert.
        for ($attempt = 0; $attempt < 2 * $policies[$policy]['limit'] + 1; $attempt++) {
            $response = $shared();
            if ($response['status'] === 429) break;
            verifyLists($response['status'] === 200 && $response['body'] === $png, 'An admitted cover GET must serve the PNG.');
        }
        foreach ([$response, $owned()] as $blocked) {
            verifyLists($blocked['status'] === 429 && $blocked['json']['error']['code'] === 'rate_limited'
                && in_array('Cache-Control: private, no-store', $blocked['headers'], true)
                && array_filter($blocked['headers'], static fn (string $header): bool =>
                    preg_match('/^Retry-After: [1-9][0-9]*$/iD', $header) === 1),
                'Shared and signed-in cover GETs must share the per-IP budget and return an uncached retry response.');
        }
    } finally {
        $database->prepare('DELETE FROM rate_limit_counters WHERE policy = ?')->execute([$policy]);
    }
}
