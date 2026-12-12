<?php

declare(strict_types=1);

namespace MyFunList\Library;

use MyFunList\Config;
use MyFunList\Http\JsonResponse;
use MyFunList\Http\PngResponse;
use Throwable;

final class LibraryDeleteDiagnostics
{
    public const ROUTE = '/api/v1/library/{entryId}';

    private bool $active = false;
    private string $phase = 'auth';
    private string $transactionOutcome = 'not_started';

    public function start(): void
    {
        $this->active = true;
        $this->phase = 'auth';
        $this->transactionOutcome = 'not_started';
    }

    public function phase(string $phase): void
    {
        $this->phase = $phase;
    }

    public function transactionOutcome(string $outcome): void
    {
        $this->transactionOutcome = $outcome;
    }

    public function finish(JsonResponse|PngResponse $response): void
    {
        if (!$this->active) return;
        $this->active = false;
        if (!$response instanceof JsonResponse) return;

        try {
            $code = $response->errorCode();
            $allowedCode = match ($code) {
                'unauthenticated', 'invalid_csrf', 'entry_not_found', 'service_unavailable', 'internal_error' => $code,
                default => null,
            };
            error_log('Library DELETE: ' . json_encode([
                'request_id' => bin2hex(random_bytes(16)),
                'time_utc' => gmdate('Y-m-d\TH:i:s\Z'),
                'release' => Config::release(),
                'route' => self::ROUTE,
                'status' => $response->status,
                'error_code' => $allowedCode,
                'phase' => $this->phase,
                'transaction_outcome' => $this->transactionOutcome,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        } catch (Throwable) {
            // Een ontbrekende diagnoseregel verandert de API-respons niet.
        }
    }
}
