<?php

declare(strict_types=1);

namespace MyFunList\Http;

final class JsonResponse
{
    private function __construct(
        public readonly int $status,
        private readonly ?array $payload,
        private readonly array $headers = [],
    ) {
    }

    public static function data(mixed $data, int $status = 200, array $headers = []): self
    {
        return new self($status, ['data' => $data], $headers);
    }

    public static function error(
        int $status,
        string $code,
        string $message,
        array $headers = [],
        ?array $fields = null,
    ): self
    {
        $error = ['code' => $code, 'message' => $message];
        if ($fields !== null) {
            $error['fields'] = $fields;
        }

        return new self($status, ['error' => $error], $headers);
    }

    public static function noContent(): self
    {
        return new self(204, null);
    }

    public function withHeaders(array $headers): self
    {
        return new self($this->status, $this->payload, array_replace($this->headers, $headers));
    }

    public function errorCode(): ?string
    {
        return $this->payload['error']['code'] ?? null;
    }

    public function body(): string
    {
        return $this->payload === null
            ? ''
            : json_encode($this->payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
    }

    public function send(): void
    {
        http_response_code($this->status);
        if ($this->payload !== null) {
            header('Content-Type: application/json; charset=utf-8');
        }

        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }

        echo $this->body();
    }
}
