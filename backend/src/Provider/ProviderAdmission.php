<?php

declare(strict_types=1);

namespace MyFunList\Provider;

use Closure;
use MyFunList\Http\ApiException;
use MyFunList\RateLimit\RateLimiter;

final class ProviderAdmission
{
    private ?string $account = null;
    private ?int $deadline = null;
    private int $starts = 0;
    private readonly array $import;

    public function __construct(private readonly RateLimiter $limiter, private readonly ?Closure $clock = null)
    {
        $this->import = (require dirname(__DIR__, 2) . '/config/resource_limits.php')['import'];
    }

    public function forAccount(string $account, Closure $work, bool $import = false): mixed
    {
        $this->account = $account;
        $this->deadline = $import ? $this->now() + $this->import['processing_ms'] : null;
        $this->starts = 0;
        try {
            return $work();
        } finally {
            $this->account = null;
            $this->deadline = null;
            $this->starts = 0;
        }
    }

    public function importExpired(): bool
    {
        return $this->deadline !== null && $this->deadline - $this->now() < 100;
    }

    public function admit(string $host): int
    {
        $provider = match ($host) {
            'api.themoviedb.org' => 'tmdb',
            'api.rawg.io' => 'rawg',
            'www.googleapis.com' => 'google-books',
        };
        $importing = $this->deadline !== null;
        if ($importing && ($this->importExpired() || $this->starts >= $this->import['outbound_starts'])) {
            throw self::deferred();
        }

        $buckets = [
            'provider_burst' => $provider, 'provider_burst_offset' => $provider, 'provider_minute' => $provider,
        ];
        // Publieke routes blijven sessievrij. Publieke reads en import delen een deelbudget.
        if ($this->account === null || $importing) {
            $buckets += [
                'provider_background_burst' => $provider, 'provider_background_offset' => $provider,
                'provider_background_minute' => $provider,
            ];
        }
        if ($this->account !== null) {
            $buckets += ['provider_write_user_minute' => $this->account, 'provider_write_user_hour' => $this->account];
        }
        if ($importing) {
            $buckets['provider_import'] = $provider;
        }

        $this->limiter->admit($buckets, beforeCommit: function (): void {
            if ($this->importExpired()) throw self::deferred();
        });
        $this->starts++;

        $remaining = $this->deadline === null ? 8000 : $this->deadline - $this->now();
        if ($remaining <= 0) throw self::deferred();

        return min(8000, $remaining);
    }

    private function now(): int
    {
        return ($this->clock ?? static fn (): int => intdiv(hrtime(true), 1_000_000))();
    }

    public static function deferred(): ApiException
    {
        return new ApiException(503, 'import_deferred', 'Import paused at the processing limit.');
    }
}
