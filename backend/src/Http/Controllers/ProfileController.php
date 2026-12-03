<?php

declare(strict_types=1);

namespace MyFunList\Http\Controllers;

use MyFunList\Auth\AuthenticatedUser;
use MyFunList\Auth\ProfileService;
use MyFunList\Http\JsonRequest;
use MyFunList\Http\JsonResponse;
use MyFunList\Infrastructure\PhpSession;

final class ProfileController
{
    private const NO_STORE = ['Cache-Control' => 'no-store'];

    public function __construct(
        private readonly ProfileService $profiles,
        private readonly PhpSession $session,
    ) {
    }

    public function show(AuthenticatedUser $identity): JsonResponse
    {
        return JsonResponse::data($this->profiles->profile($identity), headers: self::NO_STORE);
    }

    public function update(AuthenticatedUser $identity): JsonResponse
    {
        return JsonResponse::data($this->profiles->update($identity, JsonRequest::body(12288)), headers: self::NO_STORE);
    }

    public function availability(AuthenticatedUser $identity): JsonResponse
    {
        return JsonResponse::data($this->profiles->availability($identity, $_GET['username'] ?? null), headers: self::NO_STORE);
    }

    public function changePassword(AuthenticatedUser $identity): JsonResponse
    {
        $version = $this->profiles->changePassword($identity, JsonRequest::body());
        $this->session->renewAuthenticatedSession($version);

        return JsonResponse::noContent();
    }
}
