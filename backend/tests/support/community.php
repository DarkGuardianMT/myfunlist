<?php

declare(strict_types=1);

use MyFunList\Community\CommunityService;
use MyFunList\Http\ApiException;
use MyFunList\Infrastructure\Database;

function checkCommunity(
    PDO $database,
    ListsHttpClient $owner,
    ListsHttpClient $other,
    ListsHttpClient $guest,
    array $ids,
    array $tokens,
    string $suffix,
    array $entries,
    string $boardId,
): void {
    [$ownerToken, $otherToken] = $tokens;
    $read = static fn (array $query = []): array => $guest->request('GET', '/api/v1/community?' . http_build_query($query));
    $page = static function (array $query = []) use ($read): array {
        $response = $read($query);
        verifyLists($response['status'] === 200 && in_array('Cache-Control: private, no-store', $response['headers'], true)
            && !array_filter($response['headers'], static fn (string $header): bool => str_starts_with($header, 'Set-Cookie:')),
            'Community must return an anonymous uncached page.');
        return $response['json']['data'];
    };
    $items = static fn (array $query = []): array => $page($query)['items'];
    $titles = static fn (array $query = []): array => array_column($items($query), 'title');
    $profile = static fn (ListsHttpClient $client, string $csrf, string $username, string $visibility, ?string $name = null): array =>
        $client->request('PATCH', '/api/v1/profile', [
            'displayName' => $name, 'username' => $username, 'visibility' => $visibility,
            'biography' => str_repeat('é', 181) . ' biography-secret', 'avatarUrl' => 'https://images.example.test/avatar.jpg',
        ], $csrf);
    $create = static fn (ListsHttpClient $client, string $csrf, string $title, ?string $description = null): string =>
        $client->request('POST', '/api/v1/lists', ['title' => $title, 'description' => $description], $csrf)['json']['data']['id'];
    $share = static function (ListsHttpClient $client, string $csrf, string $id, string $visibility, string $kind = 'lists', bool $replace = false): ?string {
        $response = $client->request('PUT', "/api/v1/list-sharing/$kind/$id", [
            'visibility' => $visibility, 'replaceLink' => $replace,
        ], $csrf);
        verifyLists($response['status'] === 200, 'Could not change sharing settings for Community fixture.');
        return $response['json']['data']['shareToken'];
    };

    $username = 'community_' . $suffix;
    $reader = 'reader_' . $suffix;
    $second = $create($owner, $ownerToken, 'Alpha Community Picks');
    $first = $create($owner, $ownerToken, 'Zeta Community Picks', 'A Café with Oz, 100%_Real! and a \ backslash.');
    $unlisted = $create($owner, $ownerToken, 'Hidden unlisted Community Picks');
    $private = $create($owner, $ownerToken, 'Hidden private Community Picks');
    $badToken = $create($owner, $ownerToken, 'Malformed token Community Picks');
    $privateOwnerList = $create($other, $otherToken, 'Hidden owner Community Picks');
    $firstToken = $share($owner, $ownerToken, $first, 'public');
    $unlistedToken = $share($owner, $ownerToken, $unlisted, 'unlisted');
    $hiddenToken = $share($other, $otherToken, $privateOwnerList, 'public');
    $tierToken = $share($owner, $ownerToken, $boardId, 'public', 'tier-lists');
    $share($owner, $ownerToken, $badToken, 'public');
    $database->prepare("UPDATE lists SET share_token = REPEAT('A', 64), updated_at = updated_at WHERE id = ?")->execute([$badToken]);
    foreach (['book', 'movie'] as $type) {
        verifyLists($owner->request('POST', "/api/v1/lists/$first/items", ['userMediaId' => $entries[$type]], $ownerToken)['status'] === 201,
            'Could not add mixed media to the Community fixture.');
    }

    $matching = ['q' => 'Community Picks'];
    verifyLists($profile($other, $otherToken, $reader, 'private', 'Private Account')['status'] === 200
        && $titles($matching) === [] && $items(['kind' => 'tier-lists']) === []
        && $items(['kind' => 'people']) === []
        && $guest->request('GET', '/api/v1/shared/lists', shareToken: $hiddenToken)['status'] === 200,
        'Public posts owned by Private profiles must be excluded from all Community sections and remain shareable.');
    verifyLists($profile($owner, $ownerToken, $username, 'public', 'Cinema Reader')['status'] === 200,
        'Could not publish the Community fixture profile.');
    $secondToken = $share($owner, $ownerToken, $second, 'public');
    $published = $items();
    verifyLists(array_column($published, 'title') === ['Alpha Community Picks', 'Zeta Community Picks']
        && $published[1]['shareToken'] === $firstToken && $published[0]['shareToken'] === $secondToken
        && $published[1]['owner'] === ['username' => $username, 'displayName' => 'Cinema Reader']
        && $published[1]['itemCount'] === 2 && count($published[1]['artwork']) > 0
        && array_keys($published[1]) === ['title', 'description', 'itemCount', 'shareToken', 'artwork', 'tierColors', 'owner'],
        'Default Custom List discovery must show only eligible cards in publication order with a public projection.');
    $body = $read()['body'];
    verifyLists(!str_contains($body, $unlistedToken) && !str_contains($body, $hiddenToken)
        && !str_contains($body, '@example.test') && !str_contains($body, 'rating') && !str_contains($body, 'userMedia'),
        'Response data must exclude unrelated tokens and private fields.');
    foreach (['cafÉ', '100%_real!', '%', '_real', '_', '!', '\\', 'community_', 'CINEMA REA'] as $query) {
        $expected = in_array($query, ['_', 'community_', 'CINEMA REA'], true)
            ? ['Alpha Community Picks', 'Zeta Community Picks'] : ['Zeta Community Picks'];
        verifyLists($titles(['q' => $query]) === $expected, 'Community search must match only supported fields and treat special characters literally.');
    }
    verifyLists($titles(['q' => 'ZETA COMMUNITY PICKS']) === ['Zeta Community Picks']
        && $titles(['q' => 'biography-secret']) === [] && $titles(['q' => '@example.test']) === [],
        'Community search matched an unsupported field or missed a title.');
    foreach (['book', 'movie'] as $type) {
        verifyLists($titles(['media' => $type]) === ['Zeta Community Picks'], 'A mixed Custom List must match each saved media type.');
    }
    verifyLists($titles(['media' => 'tv']) === [], 'A Custom List without the selected type must be excluded.');
    foreach (['book', 'movie', 'game'] as $type) {
        $tier = $items(['kind' => 'tier-lists', 'media' => $type, 'q' => 'RANK'])[0] ?? null;
        verifyLists($tier !== null && $tier['shareToken'] === $tierToken && $tier['itemCount'] === 3
            && $tier['tierColors'][0] === 'Lime' && in_array('custom', array_column($tier['artwork'], 'source'), true),
            'A Tier List must match saved provider, custom and unranked items and include an artwork and color preview.');
    }
    verifyLists($items(['kind' => 'tier-lists', 'media' => 'tv']) === [], 'Allowed but absent Tier List item types must not match.');

    $people = $items(['kind' => 'people', 'q' => 'cinema rea']);
    verifyLists($people === [[
        'username' => $username, 'displayName' => 'Cinema Reader', 'biography' => str_repeat('é', 180) . '…',
        'avatarUrl' => 'https://images.example.test/avatar.jpg', 'counts' => ['lists' => 2, 'tier-lists' => 1],
    ]] && $items(['kind' => 'people', 'q' => strtoupper($username)]) === $people
        && $items(['kind' => 'people', 'q' => 'biography-secret']) === [],
        'People search must expose only public profile previews and eligible list counts.');
    $disabledService = new CommunityService(new Database(), false);
    $disabled = $disabledService->browse(['kind' => 'people']);
    verifyLists(!$disabled['tierListsEnabled'] && $disabled['items'][0]['counts'] === ['lists' => 2],
        'Disabled Tier Lists must not appear in People counts.');
    try {
        $disabledService->browse(['kind' => 'tier-lists']);
        verifyLists(false, 'Disabled Community Tier Lists must be rejected.');
    } catch (ApiException $error) {
        verifyLists($error->status === 404 && $error->errorCode === 'community_kind_unavailable', 'Wrong error for gated content.');
    }

    $exact = $create($owner, $ownerToken, 'Community Picks');
    $share($owner, $ownerToken, $exact, 'public');
    $replacement = $share($owner, $ownerToken, $first, 'public', replace: true);
    verifyLists($titles(['sort' => 'newest']) === ['Community Picks', 'Alpha Community Picks', 'Zeta Community Picks']
        && $titles(['sort' => 'name']) === ['Alpha Community Picks', 'Community Picks', 'Zeta Community Picks']
        && $items(['q' => 'ZETA'])[0]['shareToken'] === $replacement && $replacement !== $firstToken
        && $guest->request('GET', '/api/v1/shared/lists', shareToken: $firstToken)['status'] === 404,
        'Replacement tokens must take effect without moving a card to the front of Newest.');
    verifyLists($owner->request('PATCH', "/api/v1/lists/$first", ['title' => 'Zeta Community Picks updated'], $ownerToken)['status'] === 200
        && $titles(['sort' => 'updated'])[0] === 'Zeta Community Picks updated'
        && $titles($matching)[0] === 'Community Picks',
        'Recently updated must reflect saved list edits while Relevance prioritizes the exact title.');

    $newlyUnlisted = $share($owner, $ownerToken, $first, 'unlisted');
    $share($owner, $ownerToken, $boardId, 'private', 'tier-lists');
    verifyLists($titles(['q' => 'Zeta']) === [] && $items(['kind' => 'tier-lists']) === []
        && $guest->request('GET', '/api/v1/shared/lists', shareToken: $newlyUnlisted)['status'] === 200
        && $guest->request('GET', '/api/v1/shared/tier-lists', shareToken: $tierToken)['status'] === 404,
        'A list visibility change must remove it from Community and preserve the sharing rules.');
    $share($owner, $ownerToken, $first, 'public');
    verifyLists($titles()[0] === 'Zeta Community Picks updated' && $titles($matching)[0] === 'Community Picks',
        'Republishing must reset a list’s discovery date while Relevance prioritizes the older exact title.');
    verifyLists($profile($owner, $ownerToken, $username, 'private', 'Cinema Reader')['status'] === 200
        && $titles($matching) === [] && $items(['kind' => 'people']) === []
        && $guest->request('GET', '/api/v1/shared/lists', shareToken: $secondToken)['status'] === 200,
        'Unpublishing a profile must remove all its lists and leave their sharing links valid.');

    $renamed = 'renamed_' . $suffix;
    verifyLists($profile($owner, $ownerToken, $renamed, 'public', 'Cinema Reader')['status'] === 200
        && $items(['q' => $username]) === [] && $items(['q' => $renamed])[0]['owner']['username'] === $renamed,
        'Republishing or renaming profiles must update Community identity and search.');
    verifyLists($owner->request('DELETE', "/api/v1/lists/$first", token: $ownerToken)['status'] === 204
        && $titles(['q' => 'Zeta']) === [], 'Deleted lists must disappear on the next Community read.');
    verifyLists($other->request('DELETE', "/api/v1/lists/$privateOwnerList", token: $otherToken)['status'] === 204
        && $profile($other, $otherToken, $reader, 'public', 'Quiet Reader')['status'] === 200
        && $items(['kind' => 'people'])[0]['counts'] === ['lists' => 0, 'tier-lists' => 0],
        'A Public profile with no public lists must appear in People, ordered by when published.');
    $newHandle = 'cinema_' . $suffix;
    verifyLists($profile($owner, $ownerToken, $newHandle, 'public', 'Cinema Reader')['status'] === 200
        && $items(['q' => $renamed]) === [] && $items(['q' => $newHandle])[0]['owner']['username'] === $newHandle
        && $items(['kind' => 'people'])[0]['username'] === $reader,
        'Renaming an already Public profile must update the discoverable owner and preserve publication order.');
    verifyLists($owner->request('PATCH', '/api/v1/profile', ['displayName' => 'Cinema Updated'], $ownerToken)['status'] === 200
        && $items(['kind' => 'people', 'sort' => 'updated'])[0]['username'] === $newHandle
        && $items(['kind' => 'people', 'sort' => 'name'])[0]['displayName'] === 'Cinema Updated',
        'People sorting must reflect saved public field edits and displayed names.');

    $insert = $database->prepare("INSERT INTO lists (user_id, title, visibility, share_token, published_at)
        VALUES (?, 'Pagination tie', 'public', ?, '2020-01-01')");
    $tiedTokens = [];
    for ($index = 0; $index < 13; $index++) {
        $tiedTokens[] = bin2hex(random_bytes(32));
        $insert->execute([$ids[0], end($tiedTokens)]);
    }
    $firstPage = $page(['q' => 'Pagination tie', 'sort' => 'newest']);
    $secondPage = $page(['q' => 'Pagination tie', 'sort' => 'newest', 'page' => $firstPage['nextPage']]);
    verifyLists($firstPage['nextPage'] === 2 && $secondPage['nextPage'] === null
        && [...array_column($firstPage['items'], 'shareToken'), ...array_column($secondPage['items'], 'shareToken')] === array_reverse($tiedTokens),
        'A timestamp tie must page exactly once per eligible result in stable ID order.');

    foreach ([['kind' => 'all'], ['media' => 'music'], ['kind' => 'people', 'media' => 'book'], ['sort' => 'relevance'],
        ['page' => '10001'], ['page' => '0'], ['q' => ['array']], ['q' => str_repeat('é', 121)], ['pageSize' => '1000']] as $invalid) {
        $response = $read($invalid);
        verifyLists($response['status'] === 422 && in_array('Cache-Control: private, no-store', $response['headers'], true),
            'Community must validate parameters and send uncached errors.');
    }
    for ($attempt = 0; $attempt < 75; $attempt++) {
        $limited = $read();
        if ($limited['status'] === 429) break;
    }
    verifyLists($limited['status'] === 429 && $limited['json']['error']['code'] === 'rate_limited'
        && in_array('Cache-Control: private, no-store', $limited['headers'], true)
        && array_filter($limited['headers'], static fn (string $header): bool => str_starts_with($header, 'Retry-After: ')),
        'Community must enforce the shared per-IP limit with an uncached retry response.');

    $delete = $database->prepare('DELETE FROM lists WHERE user_id = ? AND (id IN (?, ?, ?, ?, ?) OR title = ?)');
    $delete->execute([$ids[0], $second, $unlisted, $private, $badToken, $exact, 'Pagination tie']);
    foreach ([[$owner, $ownerToken], [$other, $otherToken]] as [$client, $csrf]) {
        $client->request('PATCH', '/api/v1/profile', [
            'displayName' => null, 'username' => null, 'visibility' => 'private', 'biography' => null, 'avatarUrl' => null,
        ], $csrf);
    }
    $database->exec("DELETE FROM rate_limit_counters WHERE policy = 'community_ip'");
    echo "Community discovery HTTP checks passed.\n";
}
