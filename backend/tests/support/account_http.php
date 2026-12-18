<?php

declare(strict_types=1);

function startAccountServer(string $directory, array $flags): array
{
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
    check($socket !== false, 'Could not reserve an account HTTP port.');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $url = 'http://' . $address;
    $environment = array_merge(getenv(), array_filter($_ENV, 'is_string'), [
        'APP_ENV' => 'testing', 'DB_DATABASE' => 'myfunlist_test', 'SESSION_SAVE_PATH' => $directory,
        'ACCOUNT_RECOVERY_ENABLED' => 'false', 'OPEN_LIBRARY_PILOT_ENABLED' => 'false',
        'EMAIL_SIGNUP_ENABLED' => 'false', 'ACCOUNT_MAIL_ENABLED' => 'false',
    ], $flags);
    $process = proc_open([PHP_BINARY, '-S', $address, '-t', 'public', 'public/index.php'],
        [0 => ['pipe', 'r'], 1 => ['file', $directory . '/server.log', 'a'], 2 => ['file', $directory . '/server.log', 'a']],
        $pipes, dirname(__DIR__, 2), $environment);
    check(is_resource($process), 'Could not start the account HTTP server.');
    fclose($pipes[0]);

    for ($index = 0; $index < 50; $index++) {
        if (@file_get_contents($url . '/api/v1/health') !== false) return [$process, $url];
        usleep(100000);
    }
    proc_terminate($process);
    proc_close($process);
    throw new RuntimeException('Account HTTP server did not start.');
}

function accountRowRace(PDO $lock, array $attempts, string $path, string $query): array
{
    $multi = curl_multi_init();
    $handles = [];
    try {
        foreach ($attempts as [$url, $client, $csrfToken, $payload]) {
            $handle = curl_init($url . $path);
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => jsonBody($payload),
                CURLOPT_COOKIE => 'myfunlist_session=' . $client->cookie('myfunlist_session'),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $csrfToken],
                CURLOPT_TIMEOUT => 8,
            ]);
            curl_multi_add_handle($multi, $handle);
            $handles[] = $handle;
        }
        // Beide servers bereiken dezelfde vergrendelde rij vóór de test de write vrijgeeft.
        $deadline = microtime(true) + 4;
        do {
            curl_multi_exec($multi, $running);
            check($running === count($handles), 'A contender finished before both requests reached the user lock.');
            $waiting = 0;
            foreach ($lock->query('SHOW FULL PROCESSLIST')->fetchAll() as $process) {
                if (str_contains((string) $process['Info'], $query)
                    && str_contains((string) $process['Info'], 'FOR UPDATE')) $waiting++;
            }
            if ($waiting === count($handles)) break;
            curl_multi_select($multi, 0.02);
        } while (microtime(true) < $deadline);
        check($waiting === count($handles), 'Both submissions must contend on the database row.');
        $lock->commit();
        $deadline = microtime(true) + 8;
        do {
            curl_multi_exec($multi, $running);
            if ($running) curl_multi_select($multi, 0.05);
        } while ($running && microtime(true) < $deadline);
        check($running === 0, 'Concurrent submissions did not finish.');
        return array_map(static fn (CurlHandle $handle): int => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $handles);
    } finally {
        if ($lock->inTransaction()) $lock->rollBack();
        foreach ($handles as $handle) curl_multi_remove_handle($multi, $handle);
        curl_multi_close($multi);
    }
}
