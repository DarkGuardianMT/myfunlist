<?php

declare(strict_types=1);

namespace MyFunList\Http\Controllers;

use MyFunList\Auth\SignupService;
use MyFunList\Http\JsonRequest;
use MyFunList\Http\JsonResponse;

final class SignupController
{
    public function __construct(private readonly SignupService $signup)
    {
    }

    public function request(): JsonResponse
    {
        $this->signup->request(JsonRequest::body());
        return JsonResponse::data(['message' => 'If this address can sign up, we’ll email you a link to create your account.'], 202);
    }

    public function complete(): JsonResponse
    {
        $this->signup->complete(JsonRequest::body());
        return JsonResponse::data(['message' => 'Account created. You can now log in.'], 201);
    }
}
