<?php

declare(strict_types=1);

$phase = $argv[1] ?? '';
$directory = $argv[2] ?? '';
$release = $argv[3] ?? '';
$openLibrary = $argv[4] ?? '';
$pilotStatus = $argv[5] ?? '';

function document(string $path): array {
    return json_decode(file_get_contents($path) ?: '', true, flags: JSON_THROW_ON_ERROR);
}

$step = 'health';
try {
    $health = document("$directory/health.json");
    if (($health['data']['status'] ?? null) !== 'ok') throw new RuntimeException();
    if ($phase === 'release') {
        $step = 'backend release identity';
        if (preg_match('/^[a-f0-9]{40}$/D', $release) !== 1 || ($health['data']['release'] ?? null) !== $release) {
            throw new RuntimeException();
        }
        $step = 'frontend release identity';
        $html = file_get_contents("$directory/index.html") ?: '';
        $tag = '<meta name="myfunlist-release" content="' . $release . '">';
        if (substr_count($html, $tag) !== 1) throw new RuntimeException();
    } elseif ($phase !== 'baseline') {
        throw new RuntimeException();
    }

    if ($pilotStatus === '') exit(0);
    $step = 'Open Library';
    $expected = ['disabled' => ['404', 'not_found'], 'tester-only' => ['401', 'unauthenticated'], 'public' => ['422', 'validation_error']];
    $actual = [$pilotStatus, document("$directory/pilot.json")['error']['code'] ?? null];
    if (($expected[$openLibrary] ?? null) !== $actual) throw new RuntimeException();
} catch (Throwable) {
    fwrite(STDERR, "HTTPS verification failed: $step.\n");
    exit(1);
}
