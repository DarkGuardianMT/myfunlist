<?php

declare(strict_types=1);

namespace MyFunList\Provider;

interface IgdbTransport
{
    public function twitchToken(string $clientId, #[\SensitiveParameter] string $secret, int $deadlineNs): array;

    public function igdbGames(string $clientId, #[\SensitiveParameter] string $token, string $query, int $deadlineNs): array;
}
