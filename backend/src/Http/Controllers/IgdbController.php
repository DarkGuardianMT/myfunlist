<?php

declare(strict_types=1);

namespace MyFunList\Http\Controllers;

use Closure;
use MyFunList\Domain\IgdbPresentation;
use MyFunList\Domain\MediaRules;
use MyFunList\Http\JsonResponse;
use MyFunList\Provider\IgdbClient;
use MyFunList\Provider\IgdbProvider;
use MyFunList\Provider\IgdbTransport;
use MyFunList\Provider\ProviderException;
use MyFunList\RateLimit\RateLimitExceeded;
use MyFunList\RateLimit\RateLimitUnavailable;

final class IgdbController
{
    private const PRIVATE_HEADERS = ['Cache-Control' => 'private, no-store'];

    public function __construct(private readonly IgdbTransport $http, private readonly Closure $owned)
    {
    }

    public function search(?string $userId, array $parameters): JsonResponse
    {
        if (!$this->allowed($userId)) return self::hidden();
        unset($parameters['provider']);
        return (new DiscoverController($this->provider()))->search('game', $parameters)->withHeaders(self::PRIVATE_HEADERS);
    }

    public function show(?string $userId, string $sourceId): JsonResponse
    {
        if (isset($_SERVER['HTTP_X_ACCOUNT_ID']) && $_SERVER['HTTP_X_ACCOUNT_ID'] !== $userId) {
            return JsonResponse::error(401, 'unauthenticated', 'Authentication required.', self::PRIVATE_HEADERS);
        }
        if ($userId === null || !MediaRules::isValidSourceId('igdb', $sourceId)) return self::hidden();
        $failure = null;
        if ($this->allowed($userId)) {
            try {
                $detail = $this->provider()->resolveDetail('igdb', 'game', $sourceId);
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

    private function allowed(?string $userId): bool
    {
        if ($userId === null || !IgdbPresentation::enabled()) return false;
        $ids = self::value('IGDB_TESTER_USER_IDS');
        return strlen($ids) <= 419 && preg_match('/^[1-9][0-9]{0,19}(?:,[1-9][0-9]{0,19}){0,19}$/D', $ids) === 1
            && in_array($userId, explode(',', $ids), true);
    }

    private function provider(): IgdbProvider
    {
        return new IgdbProvider(new IgdbClient($this->http, self::value('IGDB_STATE_DIRECTORY'),
            self::value('APP_ENV'), self::value('IGDB_CLIENT_ID'), self::value('IGDB_CLIENT_SECRET')));
    }

    private static function value(string $key): string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        return is_string($value) ? $value : '';
    }

    private static function hidden(): JsonResponse
    {
        return JsonResponse::error(404, 'not_found', 'Route not found.', self::PRIVATE_HEADERS);
    }
}
