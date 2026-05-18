#!/usr/bin/env php
<?php
/**
 * MemoryGraph Cron Daemon — long-running scheduler tick loop.
 *
 * Runs mg_cron_run_tick() in a loop with a configurable sleep interval.
 * This allows scheduled jobs to execute even when the browser is closed.
 *
 * Usage:
 *   php cron_daemon.php                  # foreground with console output
 *   start /B php cron_daemon.php        # background on Windows
 *
 * Stop with Ctrl+C, or: kill <PID>  (the PID is written to runtime/cron/daemon.pid)
 *
 * Config (.env):
 *   MEMORYGRAPH_CRON_DAEMON_INTERVAL   seconds between ticks (default: 60, min: 10)
 *   MEMORYGRAPH_CRON_DAEMON_LOG_MAX   max log file bytes before rotation (default: 1048576 = 1MB)
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'env.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'cron_invoker.php';

memory_graph_load_env();

$interval = max(10, (int) (memory_graph_env('MEMORYGRAPH_CRON_DAEMON_INTERVAL', '30') ?: '30'));
$logMax   = max(65536, (int) (memory_graph_env('MEMORYGRAPH_CRON_DAEMON_LOG_MAX', '1048576') ?: '1048576'));

$runtimeDir = mg_cron_runtime_dir();
$pidFile    = $runtimeDir . DIRECTORY_SEPARATOR . 'daemon.pid';
$logFile    = $runtimeDir . DIRECTORY_SEPARATOR . 'daemon.log';

$running = true;

/**
 * Write a line to the daemon log (with rotation).
 */
function daemon_log(string $message): void {
    global $logFile, $logMax;
    $line = gmdate('Y-m-d\TH:i:s\Z') . '  ' . $message . PHP_EOL;
    @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
    if (is_file($logFile) && @filesize($logFile) > $logMax) {
        $backup = $logFile . '.1';
        if (is_file($backup)) {
            @unlink($backup);
        }
        @rename($logFile, $backup);
    }
}

/**
 * Write/refresh the PID file with current process info and heartbeat.
 */
function write_pid_file(string $path, bool $isStartup = false): void {
    $startedAt = time();
    if (!$isStartup && is_file($path)) {
        $raw = @file_get_contents($path);
        $existing = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($existing) && !empty($existing['startedAt'])) {
            $startedAt = (int) $existing['startedAt'];
        }
    }
    $payload = [
        'pid'           => getmypid(),
        'startedAt'     => $startedAt,
        'lastHeartbeat' => time(),
    ];
    @file_put_contents($path, json_encode($payload, JSON_PRETTY_PRINT));
}

/**
 * Check for a stale PID file and exit if another instance is truly running.
 */
function check_existing_pid(string $path): bool {
    if (!is_file($path)) {
        return false;
    }
    $raw = @file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return false;
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || empty($data['pid'])) {
        return false;
    }
    $pid = (int) $data['pid'];
    if ($pid <= 0) {
        return false;
    }
    // On Windows, check if the process is still running
    if (DIRECTORY_SEPARATOR === '\\') {
        $out = [];
        // tasklist /FI "PID eq <pid>" /NH returns one line if running
        @exec('tasklist /FI "PID eq ' . $pid . '" /NH 2>NUL', $out, $exitCode);
        foreach ($out as $line) {
            if (stripos($line, (string) $pid) !== false && stripos($line, 'php') !== false) {
                return true; // another instance is running
            }
        }
        return false;
    }
    // On Unix: send signal 0 to check existence
    return function_exists('posix_kill') && @posix_kill($pid, 0);
}

/**
 * Remove the PID file on shutdown.
 */
function remove_pid_file(string $path): void {
    if (is_file($path)) {
        @unlink($path);
    }
}

// --- Signal handling (best-effort; Windows has limited signal support) ---
if (function_exists('pcntl_signal')) {
    pcntl_signal(SIGINT,  function () use (&$running) { $running = false; });
    pcntl_signal(SIGTERM, function () use (&$running) { $running = false; });
}

if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
}

// --- Duplicate-instance guard ---
if (check_existing_pid($pidFile)) {
    $raw = @file_get_contents($pidFile);
    $existing = json_decode($raw ?: '{}', true);
    $existingPid = !empty($existing['pid']) ? (int) $existing['pid'] : 0;
    fwrite(STDERR, "[cron_daemon] Another instance is already running (PID {$existingPid}). Exiting." . PHP_EOL);
    exit(1);
}

// --- Startup ---
write_pid_file($pidFile, true);
daemon_log('[cron_daemon] Starting — interval=' . $interval . 's — PID=' . getmypid());
fwrite(STDERR, "[cron_daemon] Starting — tick interval: {$interval}s — PID: " . getmypid() . PHP_EOL);
fwrite(STDERR, "[cron_daemon] Log: {$logFile}" . PHP_EOL);
fwrite(STDERR, "[cron_daemon] Press Ctrl+C to stop." . PHP_EOL);

if (function_exists('set_time_limit')) {
    @set_time_limit(0);
}

// --- Main tick loop ---
while ($running) {
    $tickStart = microtime(true);

    try {
        $result = mg_cron_run_tick();
        $ran = !empty($result['ran']) ? count($result['ran']) : 0;
        $skipped = !empty($result['skipped']);
        if ($ran > 0) {
            foreach ($result['ran'] as $r) {
                $id = $r['id'] ?? '?';
                $ok = !empty($r['ok']) ? 'ok' : 'fail';
                $summary = isset($r['summary']) ? mb_substr($r['summary'], 0, 200) : '';
                daemon_log("[tick] job {$id}: {$ok} — {$summary}");
            }
            fwrite(STDERR, "[cron_daemon] Tick: {$ran} job(s) fired." . PHP_EOL);
        } elseif ($skipped) {
            daemon_log('[tick] skipped — another tick is running');
        } else {
            daemon_log('[tick] no jobs due');
        }
    } catch (Throwable $e) {
        daemon_log('[tick] ERROR: ' . $e->getMessage());
        fwrite(STDERR, "[cron_daemon] Tick error: " . $e->getMessage() . PHP_EOL);
    }

    // Refresh heartbeat PID file
    write_pid_file($pidFile, false);

    // Sleep until next interval, but wake shortly after each clock minute for minute-granularity cron.
    $elapsed = (int) round((microtime(true) - $tickStart) * 1000);
    $baseSleepMs = max(1000, ($interval * 1000) - $elapsed);
    $nowSec = time();
    $secIntoMinute = $nowSec % 60;
    $toNextMinute = ($secIntoMinute === 0) ? 60 : (60 - $secIntoMinute);
    $alignMs = min($baseSleepMs, max(1000, ($toNextMinute + 2) * 1000));
    $sleepMs = min($baseSleepMs, $alignMs);
    $slept = 0;
    while ($running && $slept < $sleepMs) {
        $chunk = min(1000, $sleepMs - $slept);
        usleep($chunk * 1000);
        $slept += $chunk;
        if (function_exists('pcntl_signal_dispatch')) {
            pcntl_signal_dispatch();
        }
    }
}

// --- Shutdown ---
daemon_log('[cron_daemon] Shutting down.');
remove_pid_file($pidFile);
fwrite(STDERR, "[cron_daemon] Stopped." . PHP_EOL);
exit(0);