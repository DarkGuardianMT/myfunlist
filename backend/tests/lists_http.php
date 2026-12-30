<?php

declare(strict_types=1);

use MyFunList\Config;
use MyFunList\Infrastructure\Database;

require dirname(__DIR__) . '/config/environment.php';

final class ListsHttpClient
{
    private array $cookies = [];

    public function __construct(private readonly string $baseUrl)
    {
    }

    public function request(string $method, string $path, array|string|null $body = null, ?string $token = null,
        ?string $shareToken = null, ?int $coverRevision = null, string $imageType = 'image/png',
        ?string $expectedAccount = null, ?int $fixtureClient = null, bool $coverUploadsOff = false,
        ?string $libraryFixture = null): array
    {
        $headers = ['Accept: application/json'];
        if (is_string($body)) {
            $headers[] = 'Content-Type: ' . $imageType;
        } elseif ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        if ($token !== null) {
            $headers[] = 'X-CSRF-Token: ' . $token;
        }
        if ($shareToken !== null) {
            $headers[] = 'X-List-Share-Token: ' . $shareToken;
        }
        if ($coverRevision !== null) {
            $headers[] = 'X-Tier-List-Revision: ' . $coverRevision;
        }
        if ($expectedAccount !== null) $headers[] = 'X-Account-ID: ' . $expectedAccount;
        if ($fixtureClient !== null) $headers[] = 'X-Fixture-Client: ' . $fixtureClient;
        if ($coverUploadsOff) $headers[] = 'X-Fixture-Cover-Uploads: off';
        if ($libraryFixture !== null) $headers[] = 'X-Fixture-Library-Outcome: ' . $libraryFixture;
        if ($this->cookies !== []) {
            $pairs = [];
            foreach ($this->cookies as $name => $value) {
                $pairs[] = $name . '=' . $value;
            }
            $headers[] = 'Cookie: ' . implode('; ', $pairs);
        }
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => is_array($body) ? json_encode($body, JSON_THROW_ON_ERROR) : ($body ?? ''),
            'ignore_errors' => true,
            'timeout' => 5,
        ]]);
        $response = file_get_contents($this->baseUrl . $path, false, $context);
        if ($response === false) {
            throw new RuntimeException('Local lists API did not respond.');
        }
        $status = (int) (preg_match('/^HTTP\/\S+ (\d{3})/', $http_response_header[0], $match)
            ? $match[1] : 0);
        foreach ($http_response_header as $header) {
            if (stripos($header, 'Set-Cookie: ') !== 0) {
                continue;
            }
            [$name, $value] = array_pad(explode('=', explode(';', substr($header, 12))[0], 2), 2, '');
            if ($value === '') {
                unset($this->cookies[$name]);
            } else {
                $this->cookies[$name] = $value;
            }
        }

        return [
            'status' => $status,
            'body' => $response,
            'json' => $response === '' || in_array('Content-Type: image/png', $http_response_header, true)
                ? null : json_decode($response, true, 512, JSON_THROW_ON_ERROR),
            'headers' => $http_response_header,
        ];
    }
}

function verifyLists(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function token(ListsHttpClient $client): string
{
    $response = $client->request('GET', '/api/v1/auth/csrf');
    $token = $response['json']['data']['csrfToken'] ?? null;
    verifyLists($response['status'] === 200 && is_string($token), 'CSRF token was not issued.');

    return $token;
}

require __DIR__ . '/support/database.php';
require __DIR__ . '/support/public_profiles.php';
require __DIR__ . '/support/community.php';
require __DIR__ . '/support/tier_list_covers.php';
$config = Config::database();
assertSafeTestDatabase($config, $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV'));
verifyLists($config['database'] === 'myfunlist_test'
    && in_array($config['host'], ['127.0.0.1', 'localhost'], true),
    'Lists tests may use only the local test database.');
$database = (new Database())->connect();
verifyLists($database->query('SELECT DATABASE()')->fetchColumn() === 'myfunlist_test',
    'Lists tests selected the wrong database.');

$socket = stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorMessage);
verifyLists($socket !== false, 'Could not reserve a local API port.');
$address = stream_socket_get_name($socket, false);
fclose($socket);
$port = (int) substr(strrchr($address, ':'), 1);
$baseUrl = 'http://127.0.0.1:' . $port;
$serverLog = dirname(__DIR__) . '/var/lists-test-server.log';
if (!is_dir(dirname($serverLog))) {
    mkdir(dirname($serverLog), 0700, true);
}
$environment = array_merge(getenv(), array_filter($_ENV, 'is_string'), [
    'APP_ENV' => 'testing', 'DB_DATABASE' => 'myfunlist_test', 'TIER_LISTS_ENABLED' => 'true',
    'TIER_LIST_CUSTOM_COVERS_ENABLED' => 'true',
    'OPEN_LIBRARY_PILOT_ENABLED' => 'false',
]);
$process = proc_open(
    [PHP_BINARY, '-d', 'error_log=', '-S', '127.0.0.1:' . $port, '-t', 'public', 'tests/support/resource_http_router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'a'], 2 => ['file', $serverLog, 'a']],
    $pipes,
    dirname(__DIR__),
    $environment,
);
verifyLists(is_resource($process), 'Could not start lists API server.');
fclose($pipes[0]);

$suffix = bin2hex(random_bytes(8));
$emails = ['lists-a-' . $suffix . '@example.test', 'lists-b-' . $suffix . '@example.test'];
$mediaIds = [];
try {
    $ready = false;
    for ($attempt = 0; $attempt < 40; $attempt++) {
        if (@file_get_contents($baseUrl . '/api/v1/health') !== false) {
            $ready = true;
            break;
        }
        usleep(100000);
    }
    verifyLists($ready, 'Lists API server did not start.');

    $anonymous = new ListsHttpClient($baseUrl);
    foreach (['/api/v1/lists', '/api/v1/lists/1'] as $path) {
        verifyLists($anonymous->request('GET', $path)['status'] === 401,
            'Anonymous list GET must return 401.');
    }
    verifyLists($anonymous->request('POST', '/api/v1/lists', ['title' => 'No'])['status'] === 401,
        'Anonymous list mutation must return 401.');

    $clients = [new ListsHttpClient($baseUrl), new ListsHttpClient($baseUrl)];
    $users = [];
    $tokens = [];
    $passwords = [];
    $insertFixtureUser = $database->prepare('INSERT INTO users (email, password_hash) VALUES (?, ?)');
    foreach ($clients as $index => $client) {
        $initialToken = token($client);
        $passwords[$index] = bin2hex(random_bytes(16));
        $insertFixtureUser->execute([$emails[$index], password_hash($passwords[$index], PASSWORD_DEFAULT)]);
        $login = $client->request('POST', '/api/v1/auth/login', [
            'email' => $emails[$index], 'password' => $passwords[$index],
        ], $initialToken);
        verifyLists($login['status'] === 200, 'Fixture account login failed.');
        $users[] = $login['json']['data']['user']['id'];
        $tokens[] = token($client);
        verifyLists($client->request('GET', '/api/v1/auth/me')['json']['data']['user']['id'] === $users[$index]
            && $client->request('GET', '/api/v1/profile')['json']['data']['user']['id'] === $users[$index],
            'Fixture account must be available from /me and Profile.');
    }
    [$a, $b] = $clients;
    [$aToken, $bToken] = $tokens;
    foreach (['/api/v1/lists', '/api/v1/tier-lists'] as $path) {
        verifyLists($b->request('GET', $path, expectedAccount: $users[0])['status'] === 401,
            'A mismatched account must not read list summaries.');
        $blocked = $b->request('POST', $path, ['title' => 'Stale list draft'], $bToken, expectedAccount: $users[0]);
        verifyLists($blocked['status'] === 401 && $blocked['json']['error']['code'] === 'unauthenticated',
            'A valid token must not authorize list creation for a mismatched account.');
        $owned = $b->request('GET', $path, expectedAccount: $users[1]);
        verifyLists($owned['status'] === 200 && ($owned['json']['data']['boards'] ?? $owned['json']['data']) === [],
            'A mismatched creation must leave the signed-in account with no lists.');
    }
    verifyLists($a->request('POST', '/api/v1/lists', ['title' => 'Missing token'])['status'] === 403,
        'List creation must require CSRF.');
    verifyLists($a->request('POST', '/api/v1/lists', [], $aToken)['status'] === 400,
        'A JSON array is not a list request object.');
    foreach ([['title' => '   '], ['title' => "Bad\nTitle"], ['title' => str_repeat('a', 121)],
        ['title' => 'Valid', 'description' => str_repeat('b', 1001)],
        ['title' => 'Valid', 'userId' => $users[1]]] as $invalid) {
        verifyLists($a->request('POST', '/api/v1/lists', $invalid, $aToken)['status'] === 422,
            'Invalid list payload must return 422.');
    }

    $created = $a->request('POST', '/api/v1/lists', [
        'title' => '  Favorites  ', 'description' => '  Mixed favorites  ',
    ], $aToken);
    $list = $created['json']['data'] ?? null;
    verifyLists($created['status'] === 201 && is_string($list['id'] ?? null)
        && $list['title'] === 'Favorites' && $list['description'] === 'Mixed favorites'
        && $list['itemCount'] === 0 && str_ends_with($list['createdAt'], 'Z'),
        'List creation must return canonical metadata.');
    $listId = $list['id'];
    $duplicateTitle = $a->request('POST', '/api/v1/lists', ['title' => 'Favorites'], $aToken);
    verifyLists($duplicateTitle['status'] === 201
        && $duplicateTitle['json']['data']['description'] === null,
        'Duplicate titles and nullable descriptions must be allowed.');
    $secondListId = $duplicateTitle['json']['data']['id'];
    $unrelatedList = $a->request('POST', '/api/v1/lists', ['title' => 'Unrelated'], $aToken);
    verifyLists($unrelatedList['status'] === 201, 'Unrelated list creation failed.');
    $unrelatedListId = $unrelatedList['json']['data']['id'];
    $otherList = $b->request('POST', '/api/v1/lists', ['title' => 'Private B'], $bToken);
    $otherListId = $otherList['json']['data']['id'];
    verifyLists(count($a->request('GET', '/api/v1/lists')['json']['data']) === 3
        && count($b->request('GET', '/api/v1/lists')['json']['data']) === 1,
        'Each user must see only their own list summaries.');
    foreach ([
        ['GET', '/api/v1/lists/' . $listId, null],
        ['PATCH', '/api/v1/lists/' . $listId, ['title' => 'No']],
        ['DELETE', '/api/v1/lists/' . $listId, null],
        ['POST', '/api/v1/lists/' . $listId . '/items', ['userMediaId' => '1']],
        ['DELETE', '/api/v1/lists/' . $listId . '/items/1', null],
    ] as [$method, $path, $body]) {
        verifyLists($anonymous->request($method, $path, $body)['status'] === 401,
            'Every private list operation must require authentication.');
    }

    foreach (['GET', 'PATCH', 'DELETE'] as $method) {
        $result = $b->request($method, '/api/v1/lists/' . $listId,
            $method === 'PATCH' ? ['title' => 'Attack'] : null, $bToken);
        verifyLists($result['status'] === 404, 'Unowned list must be hidden for ' . $method . '.');
    }
    verifyLists($b->request('GET', '/api/v1/lists/999999999999')['status'] === 404,
        'Missing and unowned lists must both return 404.');
    verifyLists($b->request('POST', '/api/v1/lists/' . $listId . '/items',
        ['userMediaId' => '1'], $bToken)['status'] === 404,
        'User B cannot add to A list.');
    verifyLists($b->request('DELETE', '/api/v1/lists/' . $listId . '/items/1',
        null, $bToken)['status'] === 404,
        'User B cannot remove from A list.');

    $insertMedia = $database->prepare(
        'INSERT INTO media (source, media_type, source_id, title, metadata) VALUES (?, ?, ?, ?, ?)',
    );
    $insertEntry = $database->prepare(
        'INSERT INTO user_media (user_id, media_id, status, rating) VALUES (?, ?, ?, ?)',
    );
    $fixtures = [
        ['google-books', 'book', 'Book', ['authors' => ['Writer'], 'coverImage' => 'https://images.example.test/book.jpg'], 'reading', 8.0],
        ['tmdb', 'movie', 'Movie', ['releaseYear' => '2025'], 'watched', 9.0],
        ['tmdb', 'tv', 'Show', ['firstAirYear' => '2024'], 'watching', null],
        ['rawg', 'game', 'Game', ['platforms' => ['PC']], 'playing', 7.5],
    ];
    $entryIds = [];
    $fixtureSourceIds = [];
    foreach ($fixtures as $index => [$source, $type, $title, $metadata, $status, $rating]) {
        $sourceId = $source === 'google-books' ? 'fixture-' . $suffix : (string) (100000000 + hexdec(substr($suffix, 0, 6)) + $index);
        $fixtureSourceIds[$type] = $sourceId;
        $insertMedia->execute([$source, $type, $sourceId, $title,
            json_encode((object) $metadata, JSON_THROW_ON_ERROR)]);
        $mediaId = $database->lastInsertId();
        $mediaIds[] = $mediaId;
        $insertEntry->execute([$users[0], $mediaId, $status, $rating]);
        $entryIds[$type] = $database->lastInsertId();
    }
    $insertEntry->execute([$users[1], $mediaIds[0], 'want-to-read', null]);
    $bEntryId = $database->lastInsertId();
    verifyLists($a->request('POST', '/api/v1/lists/' . $listId . '/items',
        ['userMediaId' => $bEntryId], $aToken)['status'] === 404,
        'User A cannot add B Library entry.');
    verifyLists($b->request('POST', '/api/v1/lists/' . $otherListId . '/items',
        ['userMediaId' => $entryIds['book']], $bToken)['status'] === 404,
        'User B cannot add A Library entry.');

    $itemsPath = '/api/v1/lists/' . $listId . '/items';
    verifyLists($a->request('POST', $itemsPath, ['userMediaId' => $entryIds['book']])['status'] === 403,
        'List item add must require CSRF.');
    usleep(2000);
    foreach ($entryIds as $entryId) {
        $added = $a->request('POST', $itemsPath, ['userMediaId' => $entryId], $aToken);
        verifyLists($added['status'] === 201 && $added['json']['data']['added'] === true,
            'Own mixed Library entries must be addable.');
    }
    verifyLists($a->request('POST', '/api/v1/lists/' . $secondListId . '/items',
        ['userMediaId' => $entryIds['book']], $aToken)['status'] === 201,
        'One Library entry may belong to multiple lists.');
    $firstBeforeDuplicate = $a->request('GET', '/api/v1/lists/' . $listId)['json']['data']['list'];
    $duplicate = $a->request('POST', $itemsPath, ['userMediaId' => $entryIds['book']], $aToken);
    verifyLists($duplicate['status'] === 200 && $duplicate['json']['data']['added'] === false,
        'Duplicate add must be idempotent.');
    $secondAfterAdd = $a->request('GET', '/api/v1/lists/' . $secondListId)['json']['data']['list'];
    verifyLists($secondAfterAdd['updatedAt'] > $duplicateTitle['json']['data']['updatedAt'],
        'Adding a membership must update its list timestamp.');
    $detail = $a->request('GET', '/api/v1/lists/' . $listId);
    $items = $detail['json']['data']['items'] ?? null;
    verifyLists($detail['status'] === 200 && count($items) === 4
        && $detail['json']['data']['list']['itemCount'] === 4
        && $detail['json']['data']['list']['updatedAt'] > $list['updatedAt']
        && $detail['json']['data']['list']['updatedAt'] === $firstBeforeDuplicate['updatedAt'],
        'List detail must contain four items and accurate count.');
    $types = array_column(array_column($items, 'media'), 'mediaType');
    sort($types);
    verifyLists($types === ['book', 'game', 'movie', 'tv'], 'Mixed media types must be preserved.');
    foreach ($items as $item) {
        verifyLists(is_string($item['userMedia']['id'])
            && is_string($item['listItem']['addedAt'])
            && !array_key_exists('password_hash', $item),
            'List items must reuse safe Library shape with list timestamp.');
    }
    $itemsPathTimestamp = $detail['json']['data']['list']['updatedAt'];

    $updatedLibrary = $a->request('PATCH', '/api/v1/library/' . $entryIds['movie'],
        ['status' => 'want-to-watch', 'rating' => 6.5], $aToken);
    verifyLists($updatedLibrary['status'] === 200, 'Library update must still work.');
    $detail = $a->request('GET', '/api/v1/lists/' . $listId)['json']['data'];
    $movies = array_values(array_filter($detail['items'],
        static fn (array $item): bool => $item['media']['mediaType'] === 'movie'));
    verifyLists($movies[0]['userMedia']['status'] === 'want-to-watch'
        && $movies[0]['userMedia']['rating'] === 6.5
        && $detail['list']['updatedAt'] === $itemsPathTimestamp,
        'List detail must reflect live Library status and rating.');

    $createdBoard = $a->request('POST', '/api/v1/tier-lists', ['title' => 'Rankings'], $aToken);
    verifyLists($createdBoard['status'] === 201, 'The sharing test needs an owned Tier List.');
    $board = $createdBoard['json']['data'];
    $boardPath = '/api/v1/tier-lists/' . $board['id'];
    $providerItem = ['source' => 'tmdb', 'mediaType' => 'movie', 'sourceId' => $fixtureSourceIds['movie']];
    $customItem = ['source' => 'custom', 'mediaType' => 'book', 'sourceId' => '57e31a84-5088-4fb4-b87d-20d811ddc45d',
        'title' => 'Private draft novel', 'year' => 2024, 'artworkImage' => 'https://images.example.test/ranked.jpg'];
    $board['tiers'][0]['items'] = [$providerItem, $customItem];
    $board['unranked'] = [['source' => 'rawg', 'mediaType' => 'game', 'sourceId' => $fixtureSourceIds['game']]];
    $updatedBoard = $a->request('PUT', $boardPath, array_intersect_key($board, array_flip([
        'title','description','allowedTypes','revision','tiers','unranked',
    ])), $aToken);
    verifyLists($updatedBoard['status'] === 200, 'The sharing fixture must preserve provider and custom ranking.');
    checkPublicProfiles($database, $a, $b, $anonymous, $users, $tokens, $suffix, $listId, $board, $entryIds['book']);
    checkCommunity($database, $a, $b, $anonymous, $users, $tokens, $suffix, $entryIds, $board['id']);
    $sharingProfile = ['displayName' => null, 'username' => 'sharing_' . $suffix, 'biography' => null,
        'avatarUrl' => null, 'visibility' => 'public'];
    verifyLists($a->request('PATCH', '/api/v1/profile', $sharingProfile, $aToken)['status'] === 200,
        'Sharing transition checks require a Public owner.');
    $ownedLists = $a->request('GET', '/api/v1/lists')['json']['data'];
    foreach (['lists' => '/api/v1/lists/' . $listId, 'tier-lists' => $boardPath] as $kind => $ownerPath) {
        $settingsPath = '/api/v1/list-sharing/' . $kind . '/' . basename($ownerPath);
        $sharedPath = '/api/v1/shared/' . $kind;
        $change = static fn (string $visibility, bool $replace = false): array =>
            $a->request('PUT', $settingsPath, ['visibility' => $visibility, 'replaceLink' => $replace], $aToken);
        $read = static fn (?string $shareToken): array => $anonymous->request('GET', $sharedPath, shareToken: $shareToken);
        $community = static function () use ($anonymous, $kind, $sharingProfile): array {
            $query = http_build_query(['kind' => $kind, 'q' => $sharingProfile['username']]);
            $response = $anonymous->request('GET', '/api/v1/community?' . $query);
            verifyLists($response['status'] === 200, 'Community reads must succeed during sharing transitions.');
            return array_column($response['json']['data']['items'], 'shareToken');
        };
        $table = $kind === 'lists' ? 'lists' : 'tier_lists';
        $publishedAt = static function () use ($database, $table, $ownerPath): ?string {
            $statement = $database->prepare("SELECT published_at FROM $table WHERE id = ?");
            $statement->execute([basename($ownerPath)]);
            return $statement->fetchColumn();
        };
        $original = $a->request('GET', $ownerPath)['json']['data'];
        $private = ['visibility' => 'private', 'shareToken' => null];
        verifyLists($a->request('GET', $settingsPath)['json']['data'] === $private && $publishedAt() === null
            && $community() === [], 'Lists must start Private and undiscoverable.');
        verifyLists($anonymous->request('GET', $settingsPath)['status'] === 401, 'Anonymous settings must remain private.');
        verifyLists($a->request('PUT', $settingsPath, ['visibility' => 'unlisted'])['status'] === 403,
            'Visibility changes must require CSRF.');
        verifyLists($b->request('GET', $settingsPath)['status'] === 404
            && $b->request('PUT', $settingsPath, ['visibility' => 'public'], $bToken)['status'] === 404,
            'Another account cannot read or modify sharing settings.');
        verifyLists($change('friends')['status'] === 422 && $change('private', true)['status'] === 422,
            'Invalid visibility settings must be rejected.');
        $missing = $read(str_repeat('f', 64));
        verifyLists($missing['status'] === 404 && $missing['json'] === $read('123')['json']
            && $missing['json'] === $read(null)['json']
            && in_array('Cache-Control: private, no-store', $missing['headers'], true),
            'Invalid and missing share links must be indistinguishable and uncacheable.');

        $unlisted = $change('unlisted')['json']['data'] ?? null;
        $unlistedToken = $unlisted['shareToken'] ?? '';
        verifyLists(preg_match('/^[a-f0-9]{64}$/D', $unlistedToken) === 1
            && $change('unlisted')['json']['data'] === $unlisted
            && $publishedAt() === null && $community() === []
            && $a->request('GET', $settingsPath)['json']['data'] === $unlisted,
            'An unlisted token must persist and a repeated visibility change must be idempotent.');
        $shared = $read($unlistedToken);
        $data = $shared['json']['data'] ?? [];
        $expectedKeys = $kind === 'lists' ? ['visibility', 'title', 'description', 'items']
            : ['visibility', 'title', 'description', 'coverId', 'tiers', 'unranked'];
        verifyLists($shared['status'] === 200 && array_keys($data) === $expectedKeys && $data['visibility'] === 'unlisted'
            && in_array('Cache-Control: private, no-store', $shared['headers'], true)
            && in_array('X-Robots-Tag: noindex', $shared['headers'], true)
            && !array_filter($shared['headers'], static fn (string $header): bool => stripos($header, 'Set-Cookie:') === 0),
            'Shared data must expose only its projection without starting a session or caching access.');
        if ($kind === 'lists') {
            verifyLists(array_column($data['items'], 'title') === array_column(array_column($original['items'], 'media'), 'title'),
                'Shared Custom Lists must preserve membership order.');
            $cards = $data['items'];
        } else {
            $rank = $data['tiers'][0];
            verifyLists(array_keys($rank) === ['name', 'color', 'items'] && $rank['name'] === 'S' && $rank['color'] === 'Lime'
                && array_column($rank['items'], 'title') === ['Movie', $customItem['title']]
                && $rank['items'][1]['year'] === 2024 && $data['unranked'][0]['title'] === 'Game',
                'Shared boards must preserve colors, order, custom metadata and the Unranked lane.');
            $cards = [...$rank['items'], ...$data['unranked']];
        }
        foreach ($cards as $card) {
            $fields = ['title', 'mediaType', 'source', 'artworkImage'];
            if ($card['source'] === 'custom') $fields[] = 'year';
            verifyLists(array_keys($card) === $fields, 'A shared card cannot expose IDs or personal tracking data.');
        }
        verifyLists($anonymous->request('PUT', $sharedPath, ['title' => 'Edited'], shareToken: $unlistedToken)['status'] === 405
            && $anonymous->request('GET', $ownerPath, shareToken: $unlistedToken)['status'] === 401
            && $b->request($kind === 'lists' ? 'PATCH' : 'PUT', $ownerPath, ['title' => 'Edited'], $bToken, $unlistedToken)['status'] === 404,
            'A share token cannot grant owner reads or write access.');
        $otherKind = $kind === 'lists' ? 'tier-lists' : 'lists';
        verifyLists($anonymous->request('GET', '/api/v1/shared/' . $otherKind, shareToken: $unlistedToken)['status'] === 404,
            'Share tokens must be resolved for the correct list type.');

        $publicToken = $change('public')['json']['data']['shareToken'];
        $publication = $publishedAt();
        verifyLists($read($unlistedToken)['status'] === 404 && $read($publicToken)['json']['data']['visibility'] === 'public'
            && is_string($publication) && $community() === [$publicToken],
            'Publishing must rotate the link and allow anonymous viewing.');
        $replaced = $change('public', true)['json']['data']['shareToken'];
        verifyLists($read($publicToken)['status'] === 404 && $read($replaced)['status'] === 200
            && $publishedAt() === $publication && $community() === [$replaced],
            'Replacing a Public link must update Community and revoke the old token while preserving publication.');
        $restricted = $change('unlisted')['json']['data']['shareToken'];
        verifyLists($read($replaced)['status'] === 404 && $read($restricted)['status'] === 200
            && $publishedAt() === null && $community() === [],
            'Returning a public list to Unlisted must revoke the public token.');
        verifyLists($change('private')['json']['data'] === $private && $read($restricted)['status'] === 404
            && $publishedAt() === null && $community() === []
            && $a->request('GET', $ownerPath)['json']['data'] === $original,
            'Making a list private must revoke sharing and preserve the exact owner view.');
        $republished = $change('public')['json']['data']['shareToken'];
        verifyLists($read($republished)['status'] === 200 && $read($restricted)['status'] === 404
            && $read($replaced)['status'] === 404 && $publishedAt() > $publication && $community() === [$republished],
            'Republishing a Private list must start a new publication period with a new link.');
        if ($kind === 'tier-lists') {
            verifyLists($a->request('DELETE', $ownerPath, ['revision' => $original['revision']], $aToken)['status'] === 204
                && $read($republished)['status'] === 404, 'Deleting a Tier List must revoke its link.');
        } else {
            $listShareToken = $republished;
        }
    }
    verifyLists($a->request('PATCH', '/api/v1/profile', array_replace($sharingProfile, ['username' => null, 'visibility' => 'private']),
        $aToken)['status'] === 200, 'Sharing checks must restore the fixture owner to a Private profile.');
    verifyLists($a->request('GET', '/api/v1/lists')['json']['data'] === $ownedLists, 'Visibility must not reorder the owner\'s lists.');

    $bookPath = $itemsPath . '/' . $entryIds['book'];
    verifyLists($a->request('DELETE', $bookPath)['status'] === 403,
        'List item removal must require CSRF.');
    verifyLists($a->request('DELETE', $bookPath, null, $aToken)['status'] === 204,
        'Removing list membership must return 204.');
    $afterDirectRemoval = $a->request('GET', '/api/v1/lists/' . $listId)['json']['data']['list'];
    verifyLists($afterDirectRemoval['updatedAt'] > $itemsPathTimestamp
        && $afterDirectRemoval['itemCount'] === 3,
        'Direct membership removal must update only the list.');
    verifyLists($a->request('DELETE', $bookPath, null, $aToken)['status'] === 404,
        'Repeated list item removal must return 404.');
    verifyLists(count($a->request('GET', '/api/v1/library')['json']['data']) === 4,
        'Removing list membership must leave Library unchanged.');
    verifyLists($a->request('POST', $itemsPath, ['userMediaId' => $entryIds['book']], $aToken)['status'] === 201,
        'Removed membership must be addable again.');
    $beforeCascade = $a->request('GET', '/api/v1/lists/' . $listId)['json']['data']['list'];
    $unrelatedA = $a->request('GET', '/api/v1/lists/' . $unrelatedListId)['json']['data']['list'];
    $unrelatedBefore = $b->request('GET', '/api/v1/lists/' . $otherListId)['json']['data']['list'];
    $readLibraryState = static function () use ($a, $listId, $secondListId): array {
        return array_map(static function (string $path) use ($a): array {
            $response = $a->request('GET', $path);
            verifyLists($response['status'] === 200, 'Library and membership checks require fresh successful reads.');
            return $response['json']['data'];
        }, ['/api/v1/library', '/api/v1/lists/' . $listId, '/api/v1/lists/' . $secondListId, '/api/v1/lists/memberships']);
    };
    $beforeFailure = $readLibraryState();
    clearstatcache(true, $serverLog);
    $logOffset = filesize($serverLog);
    verifyLists($logOffset !== false, 'Expected a private HTTP fixture log.');
    $entryPath = '/api/v1/library/' . $entryIds['book'];
    $failure = $a->request('DELETE', $entryPath, null, $aToken, libraryFixture: 'database-unavailable');
    verifyLists($failure['status'] === 503 && $failure['json'] === [
        'error' => ['code' => 'service_unavailable', 'message' => 'Service unavailable.'],
    ], 'A database initialization failure must keep the existing Library DELETE error response.');
    verifyLists($readLibraryState() === $beforeFailure,
        'A pre-delete failure must preserve the Library, memberships, and list counts and timestamps.');

    usleep(2000);
    $ambiguous = $a->request('DELETE', $entryPath, null, $aToken, libraryFixture: 'replace-after-commit');
    verifyLists($ambiguous['status'] === 503 && $ambiguous['json']['error']['code'] === 'fixture_gateway_unavailable',
        'The fixture must replace the committed response with a 503.');
    $failedRead = $a->request('GET', '/api/v1/library', libraryFixture: 'database-unavailable');
    verifyLists($failedRead['status'] === 503, 'A failed follow-up read must leave the result unconfirmed.');
    [$libraryAfterRetry, $afterLibraryRemoval, $secondAfterCascade, $membershipsAfterRetry] = $readLibraryState();
    verifyLists(!in_array($entryIds['book'], array_column(array_column($libraryAfterRetry, 'userMedia'), 'id'), true)
        && !in_array($entryIds['book'], array_column($membershipsAfterRetry['memberships'], 'userMediaId'), true),
        'Read-only recovery must see the actual deletion and all membership cascades after a replaced response.');

    $diagnostics = file_get_contents($serverLog, offset: $logOffset);
    preg_match_all('/Library DELETE: (\{[^\r\n]+\})/', (string) $diagnostics, $events);
    verifyLists(count($events[1]) === 2, 'The fixture must log both DELETEs and no follow-up reads.');
    [$failedEvent, $committedEvent] = array_map(
        static fn (string $json): array => json_decode($json, true, flags: JSON_THROW_ON_ERROR),
        $events[1],
    );
    foreach ([$failedEvent, $committedEvent] as $event) {
        verifyLists(array_keys($event) === [
            'request_id', 'time_utc', 'release', 'route', 'status', 'error_code', 'phase', 'transaction_outcome',
        ] && preg_match('/^[a-f0-9]{32}$/D', $event['request_id']) === 1
            && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $event['time_utc']) === 1
            && $event['release'] === Config::release()
            && $event['route'] === '/api/v1/library/{entryId}',
            'DELETE diagnostics must contain only the allowlisted fields and fixed route template.');
    }
    verifyLists($failedEvent['request_id'] !== $committedEvent['request_id']
        && $failedEvent['status'] === 503 && $failedEvent['error_code'] === 'service_unavailable'
        && $failedEvent['phase'] === 'auth' && $failedEvent['transaction_outcome'] === 'not_started'
        && $committedEvent['status'] === 204 && $committedEvent['error_code'] === null
        && $committedEvent['phase'] === 'commit' && $committedEvent['transaction_outcome'] === 'confirmed',
        'Private diagnostics must distinguish pre-delete failure from a committed DELETE with a replaced response.');
    $unrelatedAAfter = $a->request('GET', '/api/v1/lists/' . $unrelatedListId)['json']['data']['list'];
    $unrelatedAfter = $b->request('GET', '/api/v1/lists/' . $otherListId)['json']['data']['list'];
    verifyLists($afterLibraryRemoval['list']['itemCount'] === 3
        && count($afterLibraryRemoval['items']) === 3
        && $afterLibraryRemoval['list']['updatedAt'] > $beforeCascade['updatedAt']
        && $secondAfterCascade['list']['itemCount'] === 0
        && $secondAfterCascade['items'] === []
        && $secondAfterCascade['list']['updatedAt'] > $secondAfterAdd['updatedAt']
        && $unrelatedAAfter['updatedAt'] === $unrelatedA['updatedAt']
        && $unrelatedAfter['updatedAt'] === $unrelatedBefore['updatedAt'],
        'Library deletion must touch every affected list and preserve unrelated lists and items.');
    $countById = $database->prepare('SELECT COUNT(*) FROM user_media WHERE id = ?');
    $countById->execute([$entryIds['book']]);
    verifyLists((int) $countById->fetchColumn() === 0,
        'Library deletion must remove user_media.');

    clearstatcache(true, $serverLog);
    $rollbackLogOffset = filesize($serverLog);
    verifyLists($rollbackLogOffset !== false, 'Expected a separate log checkpoint for the missing entry DELETE.');
    $missingEntry = $a->request('DELETE', $entryPath, null, $aToken);
    verifyLists($missingEntry['status'] === 404 && $missingEntry['json'] === [
        'error' => ['code' => 'entry_not_found', 'message' => 'Library entry not found.'],
    ], 'Deleting the now-absent Library entry must return the existing 404 response.');
    $rollbackLog = file_get_contents($serverLog, offset: $rollbackLogOffset);
    preg_match_all('/Library DELETE: (\{[^\r\n]+\})/', (string) $rollbackLog, $rollbackEvents);
    verifyLists(count($rollbackEvents[1]) === 1, 'The missing entry DELETE must emit exactly one diagnostic.');
    $rollbackEvent = json_decode($rollbackEvents[1][0], true, flags: JSON_THROW_ON_ERROR);
    verifyLists($rollbackEvent['status'] === 404 && $rollbackEvent['error_code'] === 'entry_not_found'
        && $rollbackEvent['phase'] === 'transaction' && $rollbackEvent['transaction_outcome'] === 'rolled_back',
        'The missing entry diagnostic must record a rollback after the transaction started.');

    $countById = $database->prepare('SELECT COUNT(*) FROM list_items WHERE user_media_id = ?');
    $countById->execute([$entryIds['book']]);
    verifyLists((int) $countById->fetchColumn() === 0,
        'Library deletion must cascade all list memberships.');
    $countById = $database->prepare('SELECT COUNT(*) FROM media WHERE id = ?');
    $countById->execute([$mediaIds[0]]);
    verifyLists((int) $countById->fetchColumn() === 1,
        'Library deletion must retain shared media.');

    verifyLists($a->request('PATCH', '/api/v1/lists/' . $listId,
        ['title' => 'No token'])['status'] === 403, 'List edit must require CSRF.');
    foreach ([['title' => ' '], ['description' => str_repeat('x', 1001)],
        ['itemCount' => 20]] as $invalid) {
        verifyLists($a->request('PATCH', '/api/v1/lists/' . $listId, $invalid, $aToken)['status'] === 422,
            'Invalid list edit must return 422.');
    }
    $edited = $a->request('PATCH', '/api/v1/lists/' . $listId,
        ['title' => '  Nieuw 李  ', 'description' => ''], $aToken);
    verifyLists($edited['status'] === 200 && $edited['json']['data']['title'] === 'Nieuw 李'
        && $edited['json']['data']['description'] === null
        && $edited['json']['data']['updatedAt'] > $afterLibraryRemoval['list']['updatedAt'],
        'List edit must trim Unicode title and normalize empty description.');
    verifyLists($a->request('DELETE', '/api/v1/lists/' . $listId)['status'] === 403,
        'List delete must require CSRF.');
    verifyLists($a->request('DELETE', '/api/v1/lists/' . $listId, null, $aToken)['status'] === 204,
        'List deletion must return 204.');
    verifyLists($a->request('GET', '/api/v1/lists/' . $listId)['status'] === 404
        && count($a->request('GET', '/api/v1/library')['json']['data']) === 3,
        'Deleting list must not delete Library entries.');
    verifyLists($anonymous->request('GET', '/api/v1/shared/lists', shareToken: $listShareToken)['status'] === 404,
        'Deleting a Custom List must revoke its link.');

    $cached = $b->request('POST', '/api/v1/library', ['media' => [
        'source' => 'tmdb', 'mediaType' => 'movie', 'sourceId' => $fixtureSourceIds['movie'],
    ]], $bToken);
    $cachedEntryId = $cached['json']['data']['item']['userMedia']['id'] ?? null;
    verifyLists($cached['status'] === 201 && is_string($cachedEntryId),
        'A second account must add cached provider media through the API.');
    $rated = $b->request('PATCH', '/api/v1/library/' . $cachedEntryId,
        ['status' => 'watched', 'rating' => 8.5], $bToken);
    verifyLists($rated['status'] === 200 && $rated['json']['data']['userMedia']['rating'] === 8.5,
        'Full-stack Library status and rating update failed.');
    verifyLists($b->request('PATCH', '/api/v1/profile', ['displayName' => 'Private B'], $bToken)['status'] === 200
        && $a->request('GET', '/api/v1/profile')['json']['data']['user']['displayName'] === null
        && $b->request('GET', '/api/v1/profile/' . $users[0])['status'] === 404,
        'Profile changes and reads must remain scoped to the authenticated user.');
    verifyLists($b->request('POST', '/api/v1/lists/' . $otherListId . '/items',
        ['userMediaId' => $cachedEntryId], $bToken)['status'] === 201
        && $b->request('DELETE', '/api/v1/lists/' . $otherListId . '/items/' . $cachedEntryId,
            null, $bToken)['status'] === 204,
        'Full-stack membership add and removal failed.');
    verifyLists($b->request('POST', '/api/v1/auth/logout', null, $bToken)['status'] === 204
        && $b->request('GET', '/api/v1/library')['status'] === 401,
        'Logout must remove private API access.');
    $bToken = token($b);
    verifyLists($b->request('POST', '/api/v1/auth/login', [
        'email' => $emails[1], 'password' => $passwords[1],
    ], $bToken)['status'] === 200, 'Second account login failed.');
    verifyLists($b->request('GET', '/api/v1/lists/' . $otherListId)['json']['data']['list']['itemCount'] === 0
        && count($b->request('GET', '/api/v1/library')['json']['data']) === 2
        && $b->request('GET', '/api/v1/lists/' . $secondListId)['status'] === 404,
        'Library persistence, membership removal, or account isolation failed after login.');
    $persisted = array_values(array_filter($b->request('GET', '/api/v1/library')['json']['data'],
        static fn (array $item): bool => $item['userMedia']['id'] === $cachedEntryId));
    verifyLists(count($persisted) === 1 && $persisted[0]['userMedia']['status'] === 'watched'
        && $persisted[0]['userMedia']['rating'] === 8.5
        && $b->request('GET', '/api/v1/profile')['json']['data']['user']['displayName'] === 'Private B',
        'Profile, Library status, and rating must persist across logout and login.');

    checkTierListCovers($database, $a, $b, $anonymous, $aToken, token($b), $emails[0], $passwords[0], $suffix, $baseUrl);
    checkCustomTierListCoverHttp($database, $a, $b, $anonymous, $aToken, token($b), $suffix);
    echo "Lists and Tier List cover HTTP checks passed.\n";
} finally {
    if ($emails !== []) {
        $placeholders = implode(', ', array_fill(0, count($emails), '?'));
        $database->prepare('DELETE FROM users WHERE email IN (' . $placeholders . ')')->execute($emails);
    }
    foreach ($mediaIds as $mediaId) {
        $database->prepare('DELETE FROM media WHERE id = ?')->execute([$mediaId]);
    }
    proc_terminate($process);
    proc_close($process);
    @unlink($serverLog);
}
