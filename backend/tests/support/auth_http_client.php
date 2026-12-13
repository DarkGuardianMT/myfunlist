<?php

declare(strict_types=1);

final class ApiClient
{
    private array $cookies = [];

    public function __construct(private readonly string $baseUrl)
    {
    }

    public function cookie(string $name): ?string
    {
        return $this->cookies[$name] ?? null;
    }

    public function request(string $method, string $path, ?string $body = null, ?string $csrf = null, ?string $accountId = null): array
    {
        $headers = ['Accept: application/json'];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        if ($csrf !== null) {
            $headers[] = 'X-CSRF-Token: ' . $csrf;
        }
        if ($accountId !== null) {
            $headers[] = 'X-Account-Id: ' . $accountId;
        }
        if ($this->cookies !== []) {
            $pairs = [];
            foreach ($this->cookies as $name => $value) {
                $pairs[] = $name . '=' . $value;
            }
            $headers[] = 'Cookie: ' . implode('; ', $pairs);
        }

        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $body ?? '',
            'ignore_errors' => true,
            'timeout' => 5,
        ]]);
        $response = file_get_contents($this->baseUrl . $path, false, $context);
        if ($response === false) {
            throw new RuntimeException('The local API did not respond.');
        }

        $status = (int) (preg_match('/^HTTP\/\S+ (\d{3})/', $http_response_header[0], $match)
            ? $match[1] : 0);
        foreach ($http_response_header as $header) {
            if (stripos($header, 'Set-Cookie: ') !== 0) {
                continue;
            }
            $pair = explode(';', substr($header, 12))[0];
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if ($value === '' || str_contains(strtolower($header), 'max-age=0')) {
                unset($this->cookies[$name]);
            } else {
                $this->cookies[$name] = $value;
            }
        }

        return [
            'status' => $status,
            'body' => $response,
            'json' => $response === '' ? null : json_decode($response, true, 512, JSON_THROW_ON_ERROR),
            'headers' => $http_response_header,
        ];
    }
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function jsonBody(array $data): string
{
    return json_encode($data, JSON_THROW_ON_ERROR);
}

function csrf(ApiClient $client): string
{
    $response = $client->request('GET', '/api/v1/auth/csrf');
    $token = $response['json']['data']['csrfToken'] ?? null;
    check($response['status'] === 200 && is_string($token) && strlen($token) === 64,
        'CSRF endpoint must issue a random-looking token.');

    return $token;
}
