<?php

declare(strict_types=1);

namespace MyFunList\Http\Controllers;

use MyFunList\Http\JsonResponse;
use MyFunList\Infrastructure\Database;

final class HealthController
{
    public function __construct(private readonly Database $database)
    {
    }

    public function __invoke(): JsonResponse
    {
        $this->database->check();

        $data = ['status' => 'ok'];
        $path = dirname(__DIR__, 3) . '/.release';
        $release = is_file($path) ? trim((string) file_get_contents($path, length: 42)) : '';
        if (preg_match('/^[a-f0-9]{40}$/D', $release) === 1) {
            $data['release'] = $release;
        }
        return JsonResponse::data($data, headers: ['Cache-Control' => 'no-store']);
    }
}
