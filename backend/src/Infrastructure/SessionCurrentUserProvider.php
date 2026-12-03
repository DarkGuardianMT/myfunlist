<?php

declare(strict_types=1);

namespace MyFunList\Infrastructure;

use MyFunList\Auth\AuthenticatedUser;
use MyFunList\Auth\CurrentUserProvider;

final class SessionCurrentUserProvider implements CurrentUserProvider
{
    public function __construct(
        private readonly PhpSession $session,
        private readonly UserRepository $users,
    ) {
    }

    public function currentUser(): ?AuthenticatedUser
    {
        $id = $this->session->userId();

        if ($id === null) return null;
        $version = $this->session->userSessionVersion();
        if ($version === null || $version !== $this->users->sessionVersionForId($id)) {
            $this->session->clearAuthentication();
            return null;
        }
        return new AuthenticatedUser($id, $version);
    }
}
