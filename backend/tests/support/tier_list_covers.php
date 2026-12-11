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

function maximumSizeCoverPng(): string
{
    $maximum = \MyFunList\TierLists\TierListCoverPng::MAX_BYTES;
    for ($variedPixels = 1; $variedPixels <= 64; $variedPixels++) {
        $scanline = "\0" . str_repeat("\x77", $variedPixels) . str_repeat("\x22", 2880 - $variedPixels);
        $deflate = gzcompress(str_repeat($scanline, 540));
        $padding = $maximum - 57 - strlen($deflate);
        if ($padding % 5 !== 0) continue;
        // Geldige lege deflate-blokken vullen de fixture zonder metadata of extra pixels.
        $data = substr_replace($deflate, str_repeat("\0\0\0\xff\xff", intdiv($padding, 5)), 2, 0);
        $png = substr(coverPng(), 0, 33) . pack('N', strlen($data)) . 'IDAT' . $data
            . hash('crc32b', 'IDAT' . $data, true) . substr(coverPng(), -12);
        return \MyFunList\TierLists\TierListCoverPng::validate($png);
    }
    throw new RuntimeException('Could not construct an exact-limit synthetic PNG.');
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

function checkCustomTierListCoverHttp(PDO $database, ListsHttpClient $a, ListsHttpClient $b, ListsHttpClient $guest,
    string $aToken, string $bToken, string $suffix): void
{
    $board = $a->request('POST', '/api/v1/tier-lists', ['title' => 'Private cover fixture'], $aToken)['json']['data'];
    $id = $board['id'];
    $boardPath = "/api/v1/tier-lists/$id";
    $custom = "$boardPath/custom-cover";
    $revision = $board['revision'];
    $png = coverPng();
    $clearLimits = static fn () => $database->exec("DELETE FROM rate_limit_counters
        WHERE policy IN ('tier_cover_custom_minute', 'tier_cover_custom_day', 'tier_cover_reset_minute')");
    try {
        verifyLists($board['customCoversEnabled'] === true && $board['coverMode'] === 'automatic'
            && $guest->request('PUT', $custom, $png, coverRevision: $revision)['status'] === 401
            && $a->request('PUT', $custom, $png, coverRevision: $revision)['status'] === 403
            && $b->request('PUT', $custom, $png, $bToken, coverRevision: $revision)['status'] === 404
            && $a->request('PUT', $custom, $png, $aToken, coverRevision: $revision, expectedAccount: '999999999999')['status'] === 401
            && $b->request('DELETE', $custom, token: $bToken, coverRevision: $revision)['status'] === 404,
            'Custom cover writes must enforce authentication, CSRF, ownership and expected account.');
        $automatic = $a->request('PUT', "$boardPath/cover", $png, $aToken, coverRevision: $revision)['json']['data']['coverId'];
        $clearLimits();
        $text = "fixture\0metadata";
        $metadata = pack('N', strlen($text)) . 'tEXt' . $text . hash('crc32b', 'tEXt' . $text, true);
        $animation = pack('NN', 1, 0);
        $animationChunk = pack('N', strlen($animation)) . 'acTL' . $animation . hash('crc32b', 'acTL' . $animation, true);
        $upload = $a->request('PUT', $custom, substr_replace($png, $metadata, 33, 0), $aToken, coverRevision: $revision);
        verifyLists($upload['status'] === 200 && in_array('X-Fixture-Session-Released: yes', $upload['headers'], true),
            'Valid custom PNG uploads must release the session.');
        $saved = $upload['json']['data'];
        $firstId = $saved['coverId'];
        $revision++;
        $owned = "$boardPath/cover/$firstId";
        verifyLists($saved['revision'] === $revision && $saved['coverMode'] === 'custom' && $firstId !== $automatic
            && $a->request('GET', $owned)['body'] === $png
            && $a->request('GET', "$boardPath/cover/$automatic")['status'] === 404
            && $b->request('GET', $owned)['status'] === 404 && $guest->request('GET', $owned)['status'] === 401,
            'A custom PNG must atomically replace the automatic cover, normalize its bytes, and remain owner-only.');
        foreach ([
            ['image/svg+xml', $png, 415], ['image/png', 'GIF89a', 422],
            ['image/png', coverPng(959), 422], ['image/png', $png . 'extra', 422],
            ['image/png', substr_replace($png, $animationChunk, 33, 0), 422],
            ['image/png', str_repeat('x', 1048577), 413],
        ] as [$type, $body, $status]) {
            $clearLimits();
            verifyLists($a->request('PUT', $custom, $body, $aToken, coverRevision: $revision, imageType: $type)['status'] === $status
                && $a->request('GET', $owned)['body'] === $png, 'Invalid replacement must preserve the previous image.');
        }
        $clearLimits();
        $profile = ['displayName' => null, 'username' => 'private_cover_' . substr($suffix, 0, 10), 'biography' => null,
            'avatarUrl' => null, 'visibility' => 'public'];
        verifyLists($a->request('PATCH', '/api/v1/profile', $profile, $aToken)['status'] === 200, 'Fixture profile must be public.');
        foreach (['unlisted', 'public'] as $visibility) {
            $settings = $a->request('PUT', "/api/v1/list-sharing/tier-lists/$id", ['visibility' => $visibility], $aToken);
            $token = $settings['json']['data']['shareToken'];
            $shared = $guest->request('GET', '/api/v1/shared/tier-lists', shareToken: $token);
            verifyLists($shared['status'] === 200 && $shared['json']['data']['coverId'] === null
                && !str_contains($shared['body'], $firstId)
                && $guest->request('GET', "/api/v1/shared/tier-lists/cover/$firstId", shareToken: $token)['status'] === 404,
                'Valid Public and Unlisted tokens must return no private cover reference or bytes.');
        }
        foreach (['/api/v1/public-profiles/' . $profile['username'] . '?kind=tier-lists',
            '/api/v1/community?kind=tier-lists&q=Private%20cover%20fixture'] as $discovery) {
            $result = $guest->request('GET', $discovery);
            $card = array_values(array_filter($result['json']['data']['items'],
                static fn ($item) => $item['title'] === 'Private cover fixture'))[0] ?? null;
            verifyLists($result['status'] === 200 && is_array($card) && $card['coverId'] === null
                && $card['coverSources'] === [] && !array_key_exists('coverMode', $card),
                'Public discovery must keep the board discoverable while excluding private cover metadata.');
        }

        $replacement = $a->request('PUT', $custom, $png, $aToken, coverRevision: $revision)['json']['data'];
        $revision++;
        verifyLists($replacement['coverId'] !== $firstId && $a->request('GET', $owned)['status'] === 404
            && $a->request('PUT', "$boardPath/cover", $png, $aToken, coverRevision: $revision - 1)['status'] === 409
            && $a->request('PUT', "$boardPath/cover", $png, $aToken, coverRevision: $revision)['status'] === 409,
            'Old references and delayed automatic writes must be rejected after replacement.');
        $reset = $a->request('DELETE', $custom, token: $aToken, coverRevision: $revision);
        $revision++;
        verifyLists($reset['json']['data'] === ['revision' => $revision, 'coverMode' => 'automatic', 'coverId' => null]
            && $a->request('PUT', "$boardPath/cover", $png, $aToken, coverRevision: $revision - 1)['status'] === 409
            && $a->request('PUT', "$boardPath/cover", $png, $aToken, coverRevision: $revision)['status'] === 200,
            'Reset must remove the custom reference and allow only current automatic generation.');

        $clearLimits();
        $uploaded = $a->request('PUT', $custom, $png, $aToken, coverRevision: $revision)['json']['data'];
        $revision++;
        $owned = "$boardPath/cover/{$uploaded['coverId']}";
        $clearLimits();
        for ($attempt = 0; $attempt < 5; $attempt++) {
            verifyLists($a->request('PUT', $custom, 'bad image', $aToken, coverRevision: $revision, fixtureClient: 20)['status'] === 422,
                'Valid authenticated attempts count even when the PNG is rejected.');
        }
        $blocked = $a->request('PUT', $custom, $png, $aToken, coverRevision: $revision, fixtureClient: 20);
        verifyLists($blocked['status'] === 429 && $blocked['json']['error']['code'] === 'rate_limited'
            && in_array('Cache-Control: private, no-store', $blocked['headers'], true),
            'Uploads must have a durable five-attempt minute budget.');
        $database->exec("DELETE FROM rate_limit_counters WHERE policy = 'tier_cover_custom_minute'");
        $database->exec("UPDATE rate_limit_counters SET request_count = 49 WHERE policy = 'tier_cover_custom_day'");
        verifyLists($a->request('PUT', $custom, 'bad image', $aToken, coverRevision: $revision, fixtureClient: 30)['status'] === 422,
            'The final daily attempt must be admitted in a later minute.');
        $blocked = $a->request('PUT', $custom, $png, $aToken, coverRevision: $revision, fixtureClient: 30);
        verifyLists($blocked['status'] === 429 && array_filter($blocked['headers'], static fn ($header) =>
            preg_match('/^Retry-After: [1-9][0-9]*$/iD', $header)), 'Daily admission must block even with the minute budget available.');
        $disabled = $a->request('GET', $boardPath, coverUploadsOff: true)['json']['data'];
        verifyLists(!isset($disabled['customCoversEnabled']) && $disabled['coverMode'] === 'custom'
            && $a->request('PUT', $custom, $png, $aToken, coverRevision: $revision, coverUploadsOff: true)['status'] === 405
            && $a->request('GET', $owned, coverUploadsOff: true)['body'] === $png
            && $b->request('GET', $owned, coverUploadsOff: true)['status'] === 404,
            'Turning off uploads must preserve the existing owner-only cover and reject new uploads.');
        verifyLists($guest->request('DELETE', $custom, coverRevision: $revision, coverUploadsOff: true)['status'] === 401
            && $a->request('DELETE', $custom, coverRevision: $revision, coverUploadsOff: true)['status'] === 403
            && $b->request('DELETE', $custom, token: $bToken, coverRevision: $revision, coverUploadsOff: true)['status'] === 404
            && $a->request('DELETE', $custom, token: $aToken, coverRevision: $revision - 1, coverUploadsOff: true)['status'] === 409,
            'Removal with uploads off must retain sign-in, CSRF, ownership and revision protection.');
        $removed = $a->request('DELETE', $custom, token: $aToken, coverRevision: $revision, fixtureClient: 30, coverUploadsOff: true);
        $revision++;
        verifyLists($removed['status'] === 200 && $removed['json']['data']['revision'] === $revision
            && $removed['json']['data']['coverId'] === null && $a->request('GET', $owned)['status'] === 404,
            'Owner reset must remove the image with uploads off, exhausted daily admission and over-budget storage.');
        $full = $a->request('PUT', "$boardPath/cover", $png, $aToken, coverRevision: $revision, coverUploadsOff: true);
        verifyLists($full['status'] === 409 && $full['json']['error']['code'] === 'global_cover_capacity',
            'Automatic generation must respect global capacity after reset.');
        verifyLists($a->request('PUT', "$boardPath/cover", $png, $aToken, coverRevision: $revision)['status'] === 200,
            'Automatic generation must recover when capacity is available.');
        for ($attempt = 1; $attempt < 10; $attempt++) {
            verifyLists($a->request('DELETE', $custom, token: $aToken, coverRevision: $revision, fixtureClient: 30)['status'] === 200,
                'The separate reset window must allow its first ten attempts.');
        }
        verifyLists($a->request('DELETE', $custom, token: $aToken, coverRevision: $revision, fixtureClient: 30)['status'] === 429,
            'Reset must have its own short-term abuse limit.');
        verifyLists($a->request('DELETE', $boardPath, ['revision' => $revision], $aToken)['status'] === 204,
            'Board removal must stay available when cover admission is exhausted.');
    } finally {
        $clearLimits();
    }
}
