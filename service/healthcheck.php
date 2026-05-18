<?php
/**
 * Docker HEALTHCHECK: daemon PID file heartbeat must be fresh.
 */
$pidFile = __DIR__ . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'cron' . DIRECTORY_SEPARATOR . 'daemon.pid';
if (!is_file($pidFile)) {
    exit(1);
}
$raw = @file_get_contents($pidFile);
$data = is_string($raw) ? json_decode($raw, true) : null;
if (!is_array($data) || empty($data['lastHeartbeat'])) {
    exit(1);
}
$stale = time() - (int) $data['lastHeartbeat'];
$maxStale = 120;
if (getenv('MEMORYGRAPH_CRON_DAEMON_INTERVAL')) {
    $interval = max(10, (int) getenv('MEMORYGRAPH_CRON_DAEMON_INTERVAL'));
    $maxStale = max(120, $interval * 4);
}
exit($stale <= $maxStale ? 0 : 1);
