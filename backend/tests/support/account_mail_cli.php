<?php

declare(strict_types=1);

function mailCli(array $env, string ...$arguments): array
{
    $keys = array_change_key_case($env);
    $inherited = array_filter(getenv(), static fn (string $key): bool => !array_key_exists(strtolower($key), $keys),
        ARRAY_FILTER_USE_KEY);
    $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/account-mail.php', ...$arguments],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + $inherited);
    check(is_resource($process), 'Could not start the mail CLI.');
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), trim($stdout), trim($stderr)];
}
