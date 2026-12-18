<?php

declare(strict_types=1);

namespace MyFunList\RateLimit;

use RuntimeException;

final class RateLimitExceeded extends RuntimeException
{
    public function __construct(
        public readonly int $retryAfter,
        public readonly bool $shared = false,
        public readonly int $providerWideRetryAfter = 0,
    ) {
        parent::__construct($shared ? 'The provider is busy. Wait before trying again.' : 'Too many requests. Wait before trying again.');
    }

    public function errorCode(): string
    {
        return $this->shared ? 'provider_capacity' : 'rate_limited';
    }
}
