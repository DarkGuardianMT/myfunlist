<?php

declare(strict_types=1);

namespace MyFunList\Provider;

use Closure;
use MyFunList\Http\ApiException;
use MyFunList\RateLimit\RateLimiter;
use MyFunList\RateLimit\RateLimitUnavailable;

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

    public function forAccount(?string $account, Closure $work, bool $import = false): mixed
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

    public function admit(string $host, ?Closure $prepare = null): int
    {
        $provider = match ($host) {
            'api.themoviedb.org' => 'tmdb',
            'api.rawg.io' => 'rawg',
            'api.igdb.com' => 'igdb',
            'id.twitch.tv' => 'twitch',
            'www.googleapis.com' => 'google-books',
            default => throw new RateLimitUnavailable('Unknown provider for admission.'),
        };
        $importing = $this->deadline !== null;
        if ($importing && ($this->importExpired() || $this->starts >= $this->import['outbound_starts'])) {
            throw self::deferred();
        }

        $buckets = [
            'provider_burst' => $provider, 'provider_burst_offset' => $provider, 'provider_minute' => $provider,
        ];
        if ($provider === 'twitch') $buckets['twitch_renew'] = $provider;
        if ($importing) {
            $buckets += ['provider_import_burst' => $provider, 'provider_import_offset' => $provider,
                'provider_import_minute' => $provider];
        } elseif ($this->account === null) {
            $buckets += ['provider_guest_burst' => $provider, 'provider_guest_offset' => $provider,
                'provider_guest_minute' => $provider];
        }

        $address = $_SERVER['REMOTE_ADDR'] ?? '';
        $packed = is_string($address) ? @inet_pton($address) : false;
        if ($packed === false) throw new RateLimitUnavailable('Client address unavailable.');
        if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) $packed = substr($packed, 12);
        if (strlen($packed) === 16) $packed = substr($packed, 0, 8);
        // Eén identiteit per provider en netwerk én per account, over alle interactieve routes heen.
        $subjects = [$provider . ':ip:' . bin2hex($packed)];
        if ($this->account !== null) $subjects[] = $provider . ':account:' . $this->account;
        $prefix = $importing ? 'provider_bulk_client_' : 'provider_client_';
        $buckets[$prefix . 'burst'] = $subjects;
        $buckets[$prefix . 'offset'] = $subjects;
        if (!$importing) {
            $buckets[$prefix . 'minute'] = $subjects;
            // Gasten tellen ook mee voor het netwerkvenster dat na aanmelding geldt.
            if ($this->account === null) {
                foreach (['burst', 'offset', 'minute'] as $window) {
                    $buckets['provider_guest_client_' . $window] = $subjects;
                }
            }
        }

        $refund = $this->limiter->admit($buckets, beforeCommit: function (): void {
            if ($this->importExpired()) throw self::deferred();
        });
        try {
            $remaining = $this->deadline === null ? 8000 : $this->deadline - $this->now();
            if ($remaining <= 0) throw self::deferred();
            if ($prepare !== null) $prepare($remaining);
        } catch (\Throwable $error) {
            // Er is nog geen HTTP gestart. Bij onzekere opslag blijft de reservering conservatief staan.
            $refund?->__invoke();
            throw $error;
        }
        $this->starts++;

        return $remaining;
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
