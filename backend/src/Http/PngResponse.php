<?php

declare(strict_types=1);

namespace MyFunList\Http;

final class PngResponse
{
    public function __construct(private readonly string $png, private readonly array $headers = [])
    {
    }

    public function withHeaders(array $headers): self
    {
        return new self($this->png, array_replace($this->headers, $headers));
    }

    public function send(): void
    {
        http_response_code(200);
        foreach ($this->headers + [
            'Content-Type' => 'image/png',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ] as $name => $value) {
            header($name . ': ' . $value);
        }
        echo $this->png;
    }
}
