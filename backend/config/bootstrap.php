<?php

declare(strict_types=1);

use MyFunList\Http\Application;
use MyFunList\Auth\AccountRecoveryService;
use MyFunList\Auth\AuthService;
use MyFunList\Auth\AuthenticatedUser;
use MyFunList\Auth\PasswordHasher;
use MyFunList\Auth\ProfileService;
use MyFunList\Auth\PublicProfileService;
use MyFunList\Auth\SignupService;
use MyFunList\Community\CommunityService;
use MyFunList\Domain\MediaRules;
use MyFunList\Http\Controllers\AccountRecoveryController;
use MyFunList\Http\Controllers\AuthController;
use MyFunList\Http\Controllers\DiscoverController;
use MyFunList\Http\Controllers\HealthController;
use MyFunList\Http\Controllers\IgdbController;
use MyFunList\Http\Controllers\LibraryController;
use MyFunList\Http\Controllers\ListController;
use MyFunList\Http\Controllers\ListSharingController;
use MyFunList\Http\Controllers\MediaController;
use MyFunList\Http\Controllers\NetherlandsCinemaController;
use MyFunList\Http\Controllers\OpenLibraryController;
use MyFunList\Http\Controllers\ProfileController;
use MyFunList\Http\Controllers\PublicProfileController;
use MyFunList\Http\Controllers\SignupController;
use MyFunList\Http\Controllers\TierListController;
use MyFunList\Http\JsonResponse;
use MyFunList\Http\Middleware\AuthMiddleware;
use MyFunList\Http\Middleware\RateLimitMiddleware;
use MyFunList\Http\Router;
use MyFunList\Library\LibraryDeleteDiagnostics;
use MyFunList\Library\LibraryImportService;
use MyFunList\Library\LibraryService;
use MyFunList\Lists\ListService;
use MyFunList\Lists\ListSharingService;
use MyFunList\Provider\CurlProviderHttpClient;
use MyFunList\Provider\IgdbProvider;
use MyFunList\Provider\ProviderAdmission;
use MyFunList\Provider\ProviderMediaResolver;
use MyFunList\Provider\OpenLibraryPilot;
use MyFunList\Provider\OpenLibraryAccess;
use MyFunList\Provider\OpenLibraryMediaResolver;
use MyFunList\Infrastructure\MediaRepository;
use MyFunList\Infrastructure\Database;
use MyFunList\Infrastructure\PhpSession;
use MyFunList\Infrastructure\SessionCurrentUserProvider;
use MyFunList\Infrastructure\UserRepository;
use MyFunList\RateLimit\RateLimiter;
use MyFunList\TierLists\TierListDraft;
use MyFunList\TierLists\TierListMediaPreparation;
use MyFunList\TierLists\TierListService;
use MyFunList\Http\Controllers\TierListCoverController;

require __DIR__ . '/environment.php';

$router = new Router();
$database = new Database();
$session = new PhpSession();
$users = new UserRepository($database);
$passwords = new PasswordHasher();
$auth = new AuthController(
    new AuthService($users, $passwords),
    $session,
);
$profile = new ProfileController(new ProfileService($users, $passwords), $session);
$middleware = new AuthMiddleware($session, new SessionCurrentUserProvider($session, $users));
$limiter = new RateLimiter($database, require __DIR__ . '/rate_limits.php');
$limits = new RateLimitMiddleware($limiter);
$providerAdmission = new ProviderAdmission($limiter);
$pilot = OpenLibraryPilot::fromEnvironment(new CurlProviderHttpClient());
$providerHttp = new CurlProviderHttpClient($providerAdmission);
$igdbProvider = static fn (): IgdbProvider => IgdbProvider::fromEnvironment($providerHttp);
$igdb = static fn (): IgdbController => new IgdbController($igdbProvider(), static fn (string $userId, string $id): ?array =>
    (new MediaRepository($database->connect()))->findOwnedIgdb($userId, $id));
$providers = new ProviderMediaResolver($providerHttp, new OpenLibraryMediaResolver($pilot,
    static fn (string $id): ?array => (new MediaRepository($database->connect()))->findByIdentity('open-library', 'book', $id)),
    $igdbProvider);
$libraryService = new LibraryService($database, $providers, $limiter);
$library = new LibraryController($libraryService, new LibraryImportService($libraryService, $providerAdmission));
$lists = new ListController(new ListService($database, $limiter));
$discover = new DiscoverController($providers);
$media = new MediaController($providers);
$openLibrary = new OpenLibraryController($pilot);
$openLibraryAccess = OpenLibraryAccess::fromEnvironment();
$testerSearch = $middleware->requireUser(static function (AuthenticatedUser $identity) use ($openLibrary, $openLibraryAccess): JsonResponse {
    if (!$openLibraryAccess->isTester($identity->id)) {
        return JsonResponse::error(403, 'forbidden', 'Open Library pilot access is restricted.', ['Cache-Control' => 'no-store']);
    }
    return $openLibrary->search($_GET);
});

$router->add('GET', '/api/v1/health', new HealthController($database));
$router->add('GET', '/api/v1/collections/nl-cinema', new NetherlandsCinemaController(
    (string) ($_ENV['NL_CINEMA_CACHE_DIRECTORY'] ?? $_SERVER['NL_CINEMA_CACHE_DIRECTORY'] ?? getenv('NL_CINEMA_CACHE_DIRECTORY')),
    $middleware->optionalUser(static fn (?AuthenticatedUser $user): array => $providerAdmission->forAccount(
        $user?->id, $providers->netherlandsNowPlaying(...),
    )),
    checkRefreshIp: static fn (): ?int => $limiter->check('cinema_refresh_ip',
        is_string($_SERVER['REMOTE_ADDR'] ?? null) ? $_SERVER['REMOTE_ADDR'] : ''),
));
$router->add('GET', '/api/v1/pilot/open-library/search',
    // De uitgeschakelde pilot stopt in de controller; publieke reads starten geen sessie.
    static fn (): JsonResponse => !$openLibraryAccess->enabled || $openLibraryAccess->public ? $openLibrary->search($_GET) : $testerSearch());
foreach (['movie', 'tv', 'game'] as $mediaType) {
    $router->add('GET', '/api/v1/discover/' . $mediaType,
        $limits->ip('discover_ip', $middleware->optionalUser(
            static fn (?AuthenticatedUser $user): JsonResponse => $providerAdmission->forAccount(
                $user?->id, fn () => $mediaType === 'game' && ($_GET['provider'] ?? null) === 'igdb'
                    ? $igdb()->search($user?->id, $_GET)
                    : $discover->search($mediaType, $_GET),
            ),
        )));
}
foreach (['book' => 'google-books', 'movie' => 'tmdb', 'tv' => 'tmdb', 'game' => 'rawg'] as $mediaType => $source) {
    $router->add('GET', '/api/v1/media/' . $mediaType . '/' . $source . '/{sourceId}',
        $limits->ip('media_detail_ip', $middleware->optionalUser(
            static fn (?AuthenticatedUser $user, string $sourceId): JsonResponse => $providerAdmission->forAccount(
                $user?->id, fn () => $media->show($mediaType, $source, $sourceId),
            ),
        )),
        ['sourceId' => static fn (string $sourceId): bool => MediaRules::isValidSourceId($source, $sourceId)]);
}
$router->add('GET', '/api/v1/media/game/igdb/{sourceId}',
    $limits->ip('media_detail_ip', $middleware->optionalUser(
        static fn (?AuthenticatedUser $user, string $sourceId): JsonResponse => $providerAdmission->forAccount(
            $user?->id, fn () => $igdb()->show($user?->id, $sourceId),
        ),
    )),
    ['sourceId' => static fn (string $sourceId): bool => MediaRules::isValidSourceId('igdb', $sourceId)]);
$router->add('GET', '/api/v1/media/book/open-library/{sourceId}',
    $limits->ip('media_detail_ip', static fn (string $sourceId): JsonResponse => $media->show('book', 'open-library', $sourceId)),
    ['sourceId' => static fn (string $sourceId): bool => MediaRules::isValidSourceId('open-library', $sourceId)]);
$router->add('GET', '/api/v1/auth/csrf', [$auth, 'csrf']);
$signupPath = '/api/v1/auth/register';
$value = static fn (string $key): mixed => $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
if ($value('EMAIL_SIGNUP_ENABLED') === 'true' && $value('ACCOUNT_MAIL_ENABLED') === 'true') {
    $signup = new SignupController(new SignupService($database, $users, $passwords, $limiter));
    $router->add('POST', $signupPath . '/request', $middleware->csrf(
        $middleware->releaseSession($limits->ip('signup_request_ip_day',
            $limits->ip('register_ip', [$signup, 'request']),
        )),
    ));
    $router->add('POST', $signupPath . '/complete', $middleware->csrf(
        $middleware->releaseSession($limits->ip('signup_submit_ip', [$signup, 'complete'])),
    ));
}
$router->add('POST', '/api/v1/auth/login', $middleware->csrf($limits->login([$auth, 'login'])));
$router->add('POST', '/api/v1/auth/logout', $middleware->requireUser(
    $middleware->csrf([$auth, 'logout']),
));
$router->add('GET', '/api/v1/auth/me', $middleware->requireUser([$auth, 'me']));
$router->add('GET', '/api/v1/profile', $middleware->requireUser([$profile, 'show']));
$router->add('PATCH', '/api/v1/profile', $middleware->requireUser(
    $middleware->csrf([$profile, 'update']),
));
$router->add('GET', '/api/v1/profile/username-availability', $middleware->requireUser(
    $limits->user('profile_availability_user', [$profile, 'availability']),
));
$router->add('POST', '/api/v1/account/password', $middleware->requireUser(
    $middleware->csrf($limits->user('password_user', [$profile, 'changePassword'])),
));
$recoveryPath = '/api/v1/auth/recovery';
$verificationPath = '/api/v1/account/email-verification';
if ($value('ACCOUNT_RECOVERY_ENABLED') === 'true') {
    $recovery = new AccountRecoveryController(new AccountRecoveryService($database, $users, $passwords, $limiter));
    $router->add('POST', $recoveryPath . '/request', $middleware->csrf(
        $middleware->releaseSession($limits->ip('reset_request_ip', [$recovery, 'requestReset'])),
    ));
    $router->add('POST', $recoveryPath . '/reset', $middleware->csrf(
        $middleware->releaseSession($limits->ip('reset_submit_ip', [$recovery, 'resetPassword'])),
    ));
    $router->add('GET', $verificationPath, $middleware->requireUser([$recovery, 'verificationStatus']));
    $router->add('POST', $verificationPath . '/request', $middleware->requireUser($middleware->csrf(
        $middleware->releaseSession($limits->user('verify_request_user', [$recovery, 'requestVerification'])),
    )));
    $router->add('POST', $verificationPath . '/confirm', $middleware->requireUser($middleware->csrf(
        $middleware->releaseSession($limits->user('verify_submit_user', [$recovery, 'confirmVerification'])),
    )));
}
$router->add('GET', '/api/v1/library', $middleware->requireUser([$library, 'list']));
$router->add('POST', '/api/v1/library', $middleware->requireUser(
    $middleware->csrf($middleware->releaseSession(
        static fn (AuthenticatedUser $user): JsonResponse => $providerAdmission->forAccount($user->id, fn () => $library->add($user)),
    )),
));
$router->add('POST', '/api/v1/library/import', $middleware->requireUser(
    $middleware->csrf($middleware->releaseSession(
        static function (AuthenticatedUser $user) use ($limiter, $library): JsonResponse {
            $limiter->admit(['import_user' => $user->id, 'import_user_minute' => $user->id]);
            return $library->import($user);
        },
    )),
));
$router->add('PATCH', '/api/v1/library/{entryId}', $middleware->requireUser(
    $middleware->csrf([$library, 'update']),
));
$libraryDelete = new LibraryDeleteDiagnostics();
$deleteWithCsrf = $middleware->csrf(
    static fn (AuthenticatedUser $user, string $entryId): JsonResponse => $library->delete($user, $entryId, $libraryDelete),
);
$deleteWithAuth = $middleware->requireUser(
    static function (AuthenticatedUser $user, string $entryId) use ($deleteWithCsrf, $libraryDelete): JsonResponse {
        $libraryDelete->phase('csrf');
        return $deleteWithCsrf($user, $entryId);
    },
);
$router->add('DELETE', LibraryDeleteDiagnostics::ROUTE,
    static function (string $entryId) use ($deleteWithAuth, $libraryDelete): JsonResponse {
        $libraryDelete->start();
        return $deleteWithAuth($entryId);
    },
);
$router->add('GET', '/api/v1/lists', $middleware->requireUser([$lists, 'all']));
$router->add('GET', '/api/v1/lists/memberships', $middleware->requireUser([$lists, 'memberships']));
$router->add('POST', '/api/v1/lists', $middleware->requireUser(
    $middleware->csrf([$lists, 'create']),
));
$router->add('GET', '/api/v1/lists/{listId}', $middleware->requireUser([$lists, 'show']));
$router->add('PATCH', '/api/v1/lists/{listId}', $middleware->requireUser(
    $middleware->csrf([$lists, 'update']),
));
$router->add('DELETE', '/api/v1/lists/{listId}', $middleware->requireUser(
    $middleware->csrf([$lists, 'delete']),
));
$router->add('POST', '/api/v1/lists/{listId}/items', $middleware->requireUser(
    $middleware->csrf([$lists, 'addItem']),
));
$router->add('DELETE', '/api/v1/lists/{listId}/items/{entryId}', $middleware->requireUser(
    $middleware->csrf([$lists, 'removeItem']),
));

$tierListsPath = '/api/v1/tier-lists';
$tierListsEnabled = ($_ENV['TIER_LISTS_ENABLED'] ?? $_SERVER['TIER_LISTS_ENABLED'] ?? getenv('TIER_LISTS_ENABLED')) === 'true';
$community = new CommunityService($database, $tierListsEnabled);
$router->add('GET', '/api/v1/community', $limits->ip('community_ip',
    static fn (): JsonResponse => JsonResponse::data($community->browse($_GET))));
$publicProfiles = new PublicProfileController(new PublicProfileService($database, $tierListsEnabled));
$router->add('GET', '/api/v1/profile/preview', $middleware->requireUser([$publicProfiles, 'preview']));
$router->add('GET', '/api/v1/public-profiles/{username}', $limits->ip('public_profile_ip', [$publicProfiles, 'show']),
    ['username' => static fn (string $segment): bool => $segment !== '']);
if ($tierListsEnabled) {
    $customCoversEnabled = ($_ENV['TIER_LIST_CUSTOM_COVERS_ENABLED'] ?? $_SERVER['TIER_LIST_CUSTOM_COVERS_ENABLED']
        ?? getenv('TIER_LIST_CUSTOM_COVERS_ENABLED')) === 'true';
    $boards = new TierListService($database, $limiter, $customCoversEnabled);
    $tierLists = new TierListController($boards, new TierListMediaPreparation($database, $providers, $openLibraryAccess));
    $covers = new TierListCoverController($database, $boards);
    $details = $tierListsPath . '/{id}';
    $id = ['id' => TierListDraft::validId(...)];
    $router->add('GET', $tierListsPath, $middleware->requireUser([$tierLists, 'all']));
    $router->add('POST', $tierListsPath, $middleware->requireUser($middleware->csrf([$tierLists, 'create'])));
    $router->add('GET', $details, $middleware->requireUser([$tierLists, 'show']), $id);
    $router->add('PUT', $details, $middleware->requireUser($middleware->csrf([$tierLists, 'save'])), $id);
    $router->add('DELETE', $details, $middleware->requireUser($middleware->csrf([$tierLists, 'delete'])), $id);
    $coverId = ['coverId' => TierListCoverController::validId(...)];
    $router->add('PUT', $details . '/cover', $middleware->requireUser(
        $middleware->csrf($middleware->releaseSession($limits->user('tier_list_cover_user', [$covers, 'upload']))),
    ), $id);
    if ($customCoversEnabled) {
        $router->add('PUT', $details . '/custom-cover', $middleware->requireUser(
            $middleware->csrf($middleware->releaseSession($limits->userAdmission(
                ['tier_cover_custom_minute', 'tier_cover_custom_day'], [$covers, 'uploadCustom'],
            ))),
        ), $id);
    }
    $router->add('DELETE', $details . '/custom-cover', $middleware->requireUser(
        $middleware->csrf($middleware->releaseSession($limits->user('tier_cover_reset_minute', [$covers, 'resetCustom']))),
    ), $id);
    $router->add('GET', $details . '/cover/{coverId}', $middleware->requireUser(
        $limits->ip('tier_list_cover_download_ip', [$covers, 'owned']),
    ), $id + $coverId);
    $router->add('GET', '/api/v1/shared/tier-lists/cover/{coverId}',
        $limits->ip('tier_list_cover_download_ip', [$covers, 'shared']), $coverId);
    $router->add('POST', $details . '/media/prepare', $middleware->requireUser(
        $middleware->csrf($middleware->releaseSession($limits->user('tier_list_prepare_user',
            static fn (AuthenticatedUser $user, string $id): JsonResponse => $providerAdmission->forAccount(
                $user->id, fn () => $tierLists->prepare($user, $id),
            ),
        ))),
    ), $id);
}

$sharing = new ListSharingController(new ListSharingService($database));
foreach ($tierListsEnabled ? ['lists', 'tier-lists'] : ['lists'] as $kind) {
    $settings = '/api/v1/list-sharing/' . $kind . '/{id}';
    $ids = ['id' => TierListDraft::validId(...)];
    $router->add('GET', $settings, $middleware->requireUser(
        static fn (AuthenticatedUser $user, string $id): JsonResponse => $sharing->settings($user, $kind, $id),
    ), $ids);
    $router->add('PUT', $settings, $middleware->requireUser($middleware->csrf(
        static fn (AuthenticatedUser $user, string $id): JsonResponse => $sharing->update($user, $kind, $id),
    )), $ids);
    $router->add('GET', '/api/v1/shared/' . $kind, $limits->ip('list_share_ip',
        static fn (): JsonResponse => $sharing->show($kind)));
}

return new Application($router, [
    $tierListsPath, '/api/v1/list-sharing', '/api/v1/shared', '/api/v1/profile', '/api/v1/public-profiles', '/api/v1/community',
    $signupPath, $recoveryPath, $verificationPath,
], $libraryDelete);
