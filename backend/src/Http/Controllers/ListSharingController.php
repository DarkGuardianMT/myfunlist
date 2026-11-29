<?php

declare(strict_types=1);

namespace MyFunList\Http\Controllers;

use MyFunList\Auth\AuthenticatedUser;
use MyFunList\Http\JsonRequest;
use MyFunList\Http\JsonResponse;
use MyFunList\Lists\ListSharingService;

final class ListSharingController
{
    public function __construct(private readonly ListSharingService $sharing)
    {
    }

    public function settings(AuthenticatedUser $user, string $kind, string $id): JsonResponse
    {
        return JsonResponse::data($this->sharing->settings($user, $kind, $id));
    }

    public function update(AuthenticatedUser $user, string $kind, string $id): JsonResponse
    {
        return JsonResponse::data($this->sharing->update($user, $kind, $id, static fn (): array => JsonRequest::body(1024, 413)));
    }

    public function show(string $kind): JsonResponse
    {
        return JsonResponse::data($this->sharing->shared($kind, $_SERVER['HTTP_X_LIST_SHARE_TOKEN'] ?? null),
            headers: ['X-Robots-Tag' => 'noindex']);
    }
}
