<?php

declare(strict_types=1);

namespace MyFunList\Http\Middleware;

use Closure;
use MyFunList\Auth\CurrentUserProvider;
use MyFunList\Http\JsonResponse;
use MyFunList\Http\PngResponse;
use MyFunList\Infrastructure\PhpSession;

final class AuthMiddleware
{
    public function __construct(
        private readonly PhpSession $session,
        private readonly CurrentUserProvider $currentUsers,
    ) {
    }

    public function csrf(callable $next): Closure
    {
        return function (...$arguments) use ($next): JsonResponse {
            $candidate = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
            if (!$this->session->validCsrf(is_string($candidate) ? $candidate : null)) {
                return JsonResponse::error(403, 'invalid_csrf', 'Invalid CSRF token.');
            }

            return $next(...$arguments);
        };
    }

    public function releaseSession(callable $next): Closure
    {
        return function (...$arguments) use ($next): JsonResponse|PngResponse {
            $this->session->close();

            return $next(...$arguments);
        };
    }

    public function optionalUser(callable $next): Closure
    {
        return function (...$arguments) use ($next): JsonResponse {
            $identity = null;
            if ($this->session->hasCookie()) {
                try {
                    $identity = $this->currentUsers->currentUser();
                } finally {
                    $this->session->close();
                }
            }

            return $next($identity, ...$arguments);
        };
    }

    public function requireUser(callable $next): Closure
    {
        return function (...$arguments) use ($next): JsonResponse|PngResponse {
            $identity = $this->currentUsers->currentUser();
            $expectedAccount = $_SERVER['HTTP_X_ACCOUNT_ID'] ?? null;
            if ($identity === null || ($expectedAccount !== null && $expectedAccount !== $identity->id)) {
                return JsonResponse::error(401, 'unauthenticated', 'Authentication required.');
            }

            return $next($identity, ...$arguments);
        };
    }
}
