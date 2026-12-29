<?php

declare(strict_types=1);

namespace MyFunList\Http\Controllers;

use Closure;
use MyFunList\Domain\MediaRules;
use MyFunList\Http\JsonResponse;
use MyFunList\Provider\IgdbAccess;
use MyFunList\Provider\IgdbProvider;
use MyFunList\Provider\ProviderException;
use MyFunList\RateLimit\RateLimitExceeded;
use MyFunList\RateLimit\RateLimitUnavailable;

final class IgdbController
{
    private const PRIVATE_HEADERS = ['Cache-Control' => 'private, no-store'];

    public function __construct(private readonly IgdbProvider $provider, private readonly Closure $owned)
    {
    }

    public function search(?string $userId, array $parameters): JsonResponse
    {
        if (self::accountMismatch($userId)) return self::staleAccount();
        if (!IgdbAccess::allows($userId)) return self::hidden();
        unset($parameters['provider']);
        return (new DiscoverController($this->provider))->search('game', $parameters)->withHeaders(self::PRIVATE_HEADERS);
    }

    public function show(?string $userId, string $sourceId): JsonResponse
    {
        if (self::accountMismatch($userId)) return self::staleAccount();
        if ($userId === null || !MediaRules::isValidSourceId('igdb', $sourceId)) return self::hidden();
        $failure = null;
        if (IgdbAccess::allows($userId)) {
            try {
                $detail = $this->provider->resolveDetail('igdb', 'game', $sourceId);
                return JsonResponse::data($detail, headers: self::PRIVATE_HEADERS);
            } catch (ProviderException|RateLimitExceeded|RateLimitUnavailable $error) {
                $failure = $error;
            }
        }

        // Alleen eerder opgeslagen eigen bibliotheek- of borditems mogen de live leesroute vervangen.
        $game = ($this->owned)($userId, $sourceId);
        if ($game !== null && $game['sourceId'] === $sourceId && $game['source'] === 'igdb' && $game['mediaType'] === 'game') {
            return JsonResponse::data(['savedSummary' => true] + IgdbProvider::detail($game), headers: self::PRIVATE_HEADERS);
        }
        if ($failure === null) return self::hidden();
        if (!$failure instanceof ProviderException) throw $failure;
        error_log('IGDB detail failed: HTTP ' . $failure->status);
        $headers = self::PRIVATE_HEADERS;
        if ($failure->retryAfter > 0) $headers['Retry-After'] = (string) min(86400, $failure->retryAfter);
        return JsonResponse::error($failure->status, $failure->errorCode, $failure->getMessage(), $headers);
    }

    private static function accountMismatch(?string $userId): bool
    {
        return isset($_SERVER['HTTP_X_ACCOUNT_ID']) && $_SERVER['HTTP_X_ACCOUNT_ID'] !== $userId;
    }

    private static function staleAccount(): JsonResponse
    {
        return JsonResponse::error(401, 'unauthenticated', 'Authentication required.', self::PRIVATE_HEADERS);
    }

    private static function hidden(): JsonResponse
    {
        return JsonResponse::error(404, 'not_found', 'Route not found.', self::PRIVATE_HEADERS);
    }
}
