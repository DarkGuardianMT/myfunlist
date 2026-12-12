<?php

declare(strict_types=1);

namespace MyFunList\Http;

use MyFunList\Infrastructure\DatabaseUnavailable;
use MyFunList\Library\LibraryDeleteDiagnostics;
use MyFunList\RateLimit\RateLimitExceeded;
use MyFunList\RateLimit\RateLimitUnavailable;
use Throwable;

final class Application
{
    public function __construct(
        private readonly Router $router,
        private readonly array $privatePaths = [],
        private readonly ?LibraryDeleteDiagnostics $libraryDelete = null,
    ) {
    }

    public function handle(string $method, string $path): JsonResponse|PngResponse
    {
        $response = $this->dispatch($method, $path);
        $this->libraryDelete?->finish($response);
        $normalized = '/' . trim($path, '/');
        foreach ($this->privatePaths as $prefix) {
            if ($normalized === $prefix || str_starts_with($normalized, $prefix . '/')) {
                return $response->withHeaders(['Cache-Control' => 'private, no-store']);
            }
        }
        return $response;
    }

    private function dispatch(string $method, string $path): JsonResponse|PngResponse
    {
        try {
            return $this->router->dispatch($method, $path);
        } catch (ApiException $exception) {
            return JsonResponse::error(
                $exception->status,
                $exception->errorCode,
                $exception->getMessage(),
                fields: $exception->fields,
            );
        } catch (DatabaseUnavailable) {
            error_log('API database check failed');
            return JsonResponse::error(503, 'service_unavailable', 'Service unavailable.');
        } catch (RateLimitExceeded $exception) {
            return JsonResponse::error(429, $exception->errorCode(), $exception->getMessage(),
                ['Retry-After' => (string) $exception->retryAfter, 'Cache-Control' => 'no-store']);
        } catch (RateLimitUnavailable) {
            error_log('API rate limit storage failed');
            return JsonResponse::error(503, 'service_unavailable', 'Service unavailable.');
        } catch (Throwable $exception) {
            error_log('Unhandled API error: ' . get_class($exception));
            return JsonResponse::error(500, 'internal_error', 'Something went wrong.');
        }
    }
}
