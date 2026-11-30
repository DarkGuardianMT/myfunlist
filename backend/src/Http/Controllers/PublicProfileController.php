<?php

declare(strict_types=1);

namespace MyFunList\Http\Controllers;

use MyFunList\Auth\AuthenticatedUser;
use MyFunList\Auth\PublicProfileService;
use MyFunList\Http\JsonResponse;

final class PublicProfileController
{
    public function __construct(private readonly PublicProfileService $profiles)
    {
    }

    public function show(string $username): JsonResponse
    {
        return JsonResponse::data($this->profiles->show(rawurldecode($username), $_GET));
    }

    public function preview(AuthenticatedUser $identity): JsonResponse
    {
        return JsonResponse::data($this->profiles->preview($identity, $_GET));
    }
}
