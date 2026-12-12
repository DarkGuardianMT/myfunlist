<?php

declare(strict_types=1);

namespace MyFunList\Http\Controllers;

use MyFunList\Config;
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
        $release = Config::release();
        if ($release !== null) {
            $data['release'] = $release;
        }
        return JsonResponse::data($data, headers: ['Cache-Control' => 'no-store']);
    }
}
