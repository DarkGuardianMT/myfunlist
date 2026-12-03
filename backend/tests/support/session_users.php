<?php

declare(strict_types=1);

namespace MyFunList\Infrastructure;

// Deze API-dubbel maakt geen verbinding met de accountdatabase.
final class UserRepository
{
    public function __construct(Database $database)
    {
    }

    public function sessionVersionForId(string $id): ?int
    {
        return in_array($id, ['10', '20', '30'], true) ? 1 : null;
    }
}
