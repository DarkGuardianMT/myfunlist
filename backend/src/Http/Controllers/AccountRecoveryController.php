<?php

declare(strict_types=1);

namespace MyFunList\Http\Controllers;

use MyFunList\Auth\AccountRecoveryService;
use MyFunList\Auth\AuthenticatedUser;
use MyFunList\Http\JsonRequest;
use MyFunList\Http\JsonResponse;

final class AccountRecoveryController
{
    public function __construct(private readonly AccountRecoveryService $recovery)
    {
    }

    public function requestReset(): JsonResponse
    {
        $this->recovery->requestReset(JsonRequest::body());
        return JsonResponse::data(['message' => 'If this address can receive a reset link, we’ll email you instructions.'], 202);
    }

    public function resetPassword(): JsonResponse
    {
        $this->recovery->resetPassword(JsonRequest::body());
        return JsonResponse::noContent();
    }

    public function verificationStatus(AuthenticatedUser $identity): JsonResponse
    {
        return JsonResponse::data(['verified' => $this->recovery->verificationStatus($identity)]);
    }

    public function requestVerification(AuthenticatedUser $identity): JsonResponse
    {
        $this->recovery->requestVerification($identity, JsonRequest::body());
        return JsonResponse::data(['message' => 'If a new verification link is available, we’ll email it to you.'], 202);
    }

    public function confirmVerification(AuthenticatedUser $identity): JsonResponse
    {
        $this->recovery->confirmVerification($identity, JsonRequest::body());
        return JsonResponse::noContent();
    }
}
