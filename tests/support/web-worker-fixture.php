<?php

declare(strict_types=1);

namespace MyFunList\WebDiagnostic;

use RuntimeException;
use Throwable;

function requireFault(bool $condition): void
{
    if (!$condition) throw new RuntimeException('injection_failed');
}

function waitForMarker(string $marker): void
{
    $limit = hrtime(true) + 2000000000;
    while (!file_exists($marker)) {
        requireFault(hrtime(true) < $limit);
        \usleep(1000);
    }
}

function fsync(mixed $handle): bool
{
    global $action, $ledgerStaller, $firstLedgerWrite, $markers;
    if ($action === $ledgerStaller && basename(stream_get_meta_data($handle)['uri']) === 'ledger') {
        if ($firstLedgerWrite) {
            // Houd de echte ledgerlock vast totdat de andere worker een geblokkeerde poging heeft gedaan.
            requireFault(touch($markers . '/ledger-locked'));
            waitForMarker($markers . '/ledger-blocked');
        }
        if ($firstLedgerWrite || $action === 'holder') \usleep(400000);
        $firstLedgerWrite = false;
    }
    return \fsync($handle);
}

function usleep(int $microseconds): void
{
    global $controlRetryPause, $pausedControlRetry, $forcedControl;
    if ($microseconds === 1000 && $forcedControl && $controlRetryPause && !$pausedControlRetry) {
        $pausedControlRetry = true;
        \usleep($controlRetryPause);
    }
    \usleep($microseconds);
}

function flock(mixed $handle, int $operation, ?int &$blocked = null): bool
{
    global $action, $scenario, $control, $forcedControl, $ledgerPeer, $markers, $sawLedgerContention, $ledgerBlocker;
    if ($operation !== (LOCK_EX | LOCK_NB)) return \flock($handle, $operation, $blocked);

    $path = stream_get_meta_data($handle)['uri'];
    $name = basename($path);
    if ($name === $control && !$forcedControl) {
        // Laat precies één echte gedeelde leesvergrendeling de eerste schrijfpoging blokkeren.
        $reader = fopen($path, 'rb');
        requireFault(is_resource($reader));
        try {
            requireFault(\flock($reader, LOCK_SH | LOCK_NB));
            requireFault(!\flock($handle, $operation, $blocked) && $blocked === 1);
            $forcedControl = true;
            return false;
        } finally { fclose($reader); }
    }
    if ($name === 'ledger' && $ledgerPeer && !$sawLedgerContention) {
        requireFault(!\flock($handle, $operation, $blocked) && $blocked === 1);
        requireFault(touch($markers . '/ledger-blocked'));
        $sawLedgerContention = true;
        return false;
    }
    if ($name === 'ledger' && $scenario === 'ledger-timeout' && $action === 'attest' && $ledgerBlocker === null) {
        // Een tweede descriptor houdt de echte lock vast totdat de aanvraag is afgewezen.
        $ledgerBlocker = fopen($path, 'r+b');
        requireFault(is_resource($ledgerBlocker) && \flock($ledgerBlocker, LOCK_EX | LOCK_NB));
    }
    $acquired = \flock($handle, $operation, $blocked);
    if ($acquired && $name === 'fixture' && $scenario === 'lost-exclusion' && $action === 'holder') {
        // Simuleer verlies van de lock. De contender moet daarna echt dezelfde inode kunnen vergrendelen.
        requireFault(\flock($handle, LOCK_UN));
    }
    return $acquired;
}

// Lokale bestandsproeven, nooit HTTP-verkeer of echte configuratie.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
set_error_handler(static fn (): bool => true);
ob_start();
$result = ['status' => 'inconclusive'];
$success = false;
try {
    if (PHP_SAPI !== 'cli') throw new RuntimeException();
    $action = $argv[1] ?? '';
    $scenario = $argv[2] ?? '';
    $control = in_array($scenario, ['control-contention', 'contender-pause', 'contender-late-retry'], true)
        ? (['holder' => 'ready', 'contender' => 'ack'][$action] ?? null) : null;
    $ledgerStaller = ['holder-stall' => 'holder', 'ready-stall' => 'ready'][$scenario] ?? null;
    $ledgerPeer = $ledgerStaller !== null && $action !== $ledgerStaller && in_array($action, ['holder', 'ready'], true);
    $controlRetryPause = $action === 'contender'
        ? (['contender-pause' => 150000, 'contender-late-retry' => 1100000][$scenario] ?? 0) : 0;
    $forcedControl = $pausedControlRetry = $sawLedgerContention = false;
    $firstLedgerWrite = true;
    $ledgerBlocker = null;
    require dirname(__DIR__, 2) . '/diagnostics/web-worker/Policy.php';
    require dirname(__DIR__, 2) . '/diagnostics/web-worker/Fixture.php';
    $config = json_decode(stream_get_contents(STDIN, 8193), true, 12, JSON_THROW_ON_ERROR);
    $markers = dirname($config['fixture_parent']);
    Policy::need(str_starts_with(basename($markers), 'mfl-web-worker-'));
    if ($ledgerPeer) waitForMarker($markers . '/ledger-locked');
    $fixture = new Fixture($config);
    if ($action === 'prepare') {
        $fixture->prepare();
        $result = Policy::result('pass');
    } elseif ($action === 'offline-cleanup') {
        $result = $fixture->cleanupOffline();
    } else {
        $result = $fixture->execute($action);
    }
    requireFault(($control === null || $forcedControl) && (!$controlRetryPause || $pausedControlRetry));
    requireFault(($action !== $ledgerStaller || !$firstLedgerWrite) && (!$ledgerPeer || $sawLedgerContention));
    $success = true;
} catch (Throwable $error) {
    if (class_exists(Policy::class)) $result = Policy::result('inconclusive');
    // Alleen vaste codes via de lokale testpipe, buiten stdout, stderr en het HTTP-protocol.
    $reason = $error->getMessage();
    $diagnostics = PHP_SAPI === 'cli' ? fopen('php://fd/3', 'wb') : false;
    if (is_resource($diagnostics)) {
        fwrite($diagnostics, in_array($reason, ['ledger_wait', 'control_wait', 'peer_wait', 'worker_deadline',
            'exclusion_violation', 'injection_failed'], true) ? $reason : 'fixture_failure');
        fclose($diagnostics);
    }
}
ob_end_clean();
echo json_encode($result, JSON_THROW_ON_ERROR), "\n";
exit($success ? 0 : 1);
