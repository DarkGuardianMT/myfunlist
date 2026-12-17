<?php

declare(strict_types=1);

namespace MyFunList\Auth;

use Closure;
use CurlHandle;
use InvalidArgumentException;
use JsonException;

final class ResendAccountMailTransport
{
    private const ENDPOINT = 'https://api.resend.com/emails';
    private const TEST_SENDER = 'onboarding@resend.dev';
    private int|float|null $lastRequestStarted = null;

    /** @param null|Closure(string, list<string>, string): array{int, string} $post */
    public function __construct(
        #[\SensitiveParameter] private readonly string $apiKey,
        private readonly string $from,
        private readonly ?string $testRecipient = null,
        private readonly ?Closure $post = null,
    ) {
        if (preg_match('/\Are_[a-zA-Z0-9_-]+\z/', $apiKey) !== 1) {
            throw new InvalidArgumentException('RESEND_API_KEY must contain a Resend API key.');
        }
        if (!self::isMailbox($from)) {
            throw new InvalidArgumentException('ACCOUNT_MAIL_FROM must contain a single sender address.');
        }
        if ($testRecipient !== null && (!self::isMailbox($testRecipient) || $from !== self::TEST_SENDER)) {
            throw new InvalidArgumentException('Resend test delivery requires onboarding@resend.dev and one test recipient.');
        }
        if ($testRecipient === null && str_ends_with(strtolower($from), '@resend.dev')) {
            throw new InvalidArgumentException('The resend.dev sender requires a configured test recipient.');
        }
    }

    public function send(string $recipient, string $subject, #[\SensitiveParameter] string $text): void
    {
        if (!self::isMailbox($recipient)) {
            throw new ResendDeliveryFailed('invalid_recipient');
        }
        if ($this->testRecipient !== null && strcasecmp($recipient, $this->testRecipient) !== 0) {
            throw new ResendDeliveryFailed('test_recipient_mismatch');
        }
        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'Accept: application/json',
            'Content-Type: application/json',
            'User-Agent: MyFunList/1.0',
        ];
        $body = json_encode([
            'from' => 'MyFunList <' . $this->from . '>',
            'to' => [$recipient],
            'subject' => $subject,
            'text' => $text,
        ], JSON_THROW_ON_ERROR);

        [$status, $response] = ($this->post ?? $this->postJson(...))(self::ENDPOINT, $headers, $body);
        if ($status < 200 || $status >= 300) {
            throw new ResendDeliveryFailed('http_status=' . $status);
        }
        try {
            $accepted = json_decode($response, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ResendDeliveryFailed('invalid_response');
        }
        if (!is_string($accepted['id'] ?? null)
            || preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $accepted['id']) !== 1) {
            throw new ResendDeliveryFailed('invalid_response');
        }
    }

    private static function isMailbox(string $address): bool
    {
        return preg_match('/[\x00-\x20\x7f<>,]/', $address) === 0
            && filter_var($address, FILTER_VALIDATE_EMAIL) !== false;
    }

    private function postJson(string $url, #[\SensitiveParameter] array $headers, #[\SensitiveParameter] string $body): array
    {
        $handle = curl_init($url);
        if (!$handle instanceof CurlHandle) {
            throw new ResendDeliveryFailed('transport_setup');
        }

        $response = '';
        try {
            if (!curl_setopt_array($handle, [
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_WRITEFUNCTION => static function (CurlHandle $_handle, string $chunk) use (&$response): int {
                    if (strlen($response) + strlen($chunk) > 16384) {
                        return 0;
                    }
                    $response .= $chunk;
                    return strlen($chunk);
                },
            ])) {
                throw new ResendDeliveryFailed('transport_setup');
            }
            // Doseer de aanvragen binnen een batch. De scheduler voorkomt overlappende batches.
            if ($this->lastRequestStarted !== null) {
                $wait = 1000000 - (int) ((hrtime(true) - $this->lastRequestStarted) / 1000);
                if ($wait > 0) usleep($wait);
            }
            $this->lastRequestStarted = hrtime(true);
            if (curl_exec($handle) === false) {
                throw new ResendDeliveryFailed('transport_error curl=' . curl_errno($handle));
            }
            return [(int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $response];
        } finally {
            curl_close($handle);
        }
    }
}
