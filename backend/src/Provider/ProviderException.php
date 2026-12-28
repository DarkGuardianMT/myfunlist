<?php

declare(strict_types=1);

namespace MyFunList\Provider;

use RuntimeException;

final class ProviderException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly int $retryAfter = 0,
        public readonly ?int $upstreamStatus = null,
    ) {
        parent::__construct($message);
    }
}
