<?php

declare(strict_types=1);

namespace MyFunList\Http\Controllers;

use MyFunList\Auth\AuthenticatedUser;
use MyFunList\Http\ApiException;
use MyFunList\Http\JsonResponse;
use MyFunList\Http\PngResponse;
use MyFunList\Infrastructure\Database;
use MyFunList\Infrastructure\TierListCoverRepository;
use MyFunList\Lists\ListSharingService;
use MyFunList\TierLists\TierListCoverPng;
use MyFunList\TierLists\TierListDraft;
use MyFunList\TierLists\TierListService;

final class TierListCoverController
{
    public function __construct(private readonly Database $database, private readonly TierListService $boards)
    {
    }

    public static function validId(string $value): bool
    {
        return preg_match('/^[a-f0-9]{32}$/D', $value) === 1;
    }

    public function upload(AuthenticatedUser $user, string $id): JsonResponse
    {
        $revision = $_SERVER['HTTP_X_TIER_LIST_REVISION'] ?? '';
        if (preg_match('/^[1-9][0-9]{0,9}$/D', $revision) !== 1 || (int) $revision > TierListDraft::MAX_REVISION) {
            throw new ApiException(422, 'validation_error', 'Supply the saved tier list revision.');
        }
        return JsonResponse::data($this->boards->saveCover($user, $id, (int) $revision, TierListCoverPng::read()));
    }

    public function owned(AuthenticatedUser $user, string $id, string $coverId): PngResponse
    {
        return self::image((new TierListCoverRepository($this->database->connect()))->owned($user->id, $id, $coverId));
    }

    public function shared(string $coverId): PngResponse
    {
        $token = $_SERVER['HTTP_X_LIST_SHARE_TOKEN'] ?? null;
        if (!ListSharingService::validToken($token)) {
            return self::image(false);
        }
        return self::image((new TierListCoverRepository($this->database->connect()))->shared($token, $coverId));
    }

    private static function image(string|false $png): PngResponse
    {
        if ($png === false) {
            throw new ApiException(404, 'cover_not_found', 'Tier list cover not found.');
        }
        return new PngResponse($png);
    }
}
