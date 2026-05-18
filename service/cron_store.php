<?php

require_once __DIR__ . DIRECTORY_SEPARATOR . 'cron_schedule.php';

if (!function_exists('mb_substr')) {
    function mb_substr($string, $start, $length = null, $encoding = null) {
        $string = (string) $string;
        $start = (int) $start;
        if ($length === null) {
            return substr($string, $start);
        }
        return substr($string, $start, (int) $length);
    }
}

if (!function_exists('mb_strlen')) {
    function mb_strlen($string, $encoding = null) {
        return strlen((string) $string);
    }
}

function mg_cron_runtime_dir(): string {
    $path = __DIR__ . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'cron';
    if (!is_dir($path)) {
        @mkdir($path, 0777, true);
    }
    return $path;
}

function mg_cron_jobs_path(): string {
    return mg_cron_runtime_dir() . DIRECTORY_SEPARATOR . 'jobs.json';
}

function mg_cron_new_job_id(): string {
    return bin2hex(random_bytes(16));
}

/** Stable graph node id: child under the Jobs hub (3D + panels). */
function mg_cron_job_node_id(string $jobId): string {
    $jobId = preg_replace('/[^a-f0-9]/i', '', $jobId);
    return 'job_cron_' . ($jobId !== '' ? strtolower($jobId) : 'unknown');
}

/**
 * Accept canonical { version, jobs } or legacy flat array rows from older writers.
 *
 * @param mixed $decoded
 */
function mg_cron_normalize_jobs_document($decoded): array {
    if (!is_array($decoded)) {
        return ['version' => 1, 'jobs' => []];
    }
    if (isset($decoded['jobs']) && is_array($decoded['jobs'])) {
        $decoded['version'] = 1;
        $decoded['jobs'] = array_values($decoded['jobs']);
        return $decoded;
    }
    $isList = array_keys($decoded) === range(0, count($decoded) - 1);
    if (!$isList) {
        return ['version' => 1, 'jobs' => []];
    }
    $jobs = [];
    foreach ($decoded as $row) {
        if (!is_array($row)) {
            continue;
        }
        if (isset($row['schedule']) && is_array($row['schedule']) && isset($row['payload']) && is_array($row['payload'])) {
            $jobs[] = $row;
            continue;
        }
        $id = trim((string) ($row['id'] ?? ''));
        if ($id === '') {
            $id = mg_cron_new_job_id();
        }
        $name = mg_cron_sanitize_name((string) ($row['name'] ?? 'Scheduled job'));
        $cron = trim((string) ($row['cron'] ?? ''));
        $tz = trim((string) ($row['tz'] ?? $row['timezone'] ?? ''));
        if ($tz === '') {
            $tz = date_default_timezone_get() ?: 'America/Chicago';
        }
        $kind = strtolower(trim((string) ($row['kind'] ?? 'cron')));
        if ($kind !== 'cron' || $cron === '' || !mg_cron_expression_valid($cron)) {
            continue;
        }
        $message = '';
        if (isset($row['payload']) && is_array($row['payload'])) {
            $message = trim((string) ($row['payload']['message'] ?? ''));
        }
        if ($message === '') {
            $message = trim((string) ($row['message'] ?? ''));
        }
        if ($message === '') {
            continue;
        }
        $now = time();
        $jobs[] = [
            'id' => $id,
            'name' => $name,
            'enabled' => !array_key_exists('enabled', $row) || $row['enabled'] !== false,
            'createdAt' => isset($row['createdAt']) ? (int) $row['createdAt'] : $now,
            'updatedAt' => isset($row['updatedAt']) ? (int) $row['updatedAt'] : $now,
            'schedule' => [
                'kind' => 'cron',
                'cron' => preg_replace('/\s+/', ' ', $cron),
                'timezone' => $tz,
            ],
            'payload' => [
                'kind' => 'agentTurn',
                'message' => $message,
            ],
            'model' => isset($row['model']) && is_array($row['model']) ? $row['model'] : [
                'provider' => '',
                'model' => '',
                'temperature' => null,
            ],
            'runtime' => isset($row['runtime']) && is_array($row['runtime']) ? $row['runtime'] : [
                'lastFiredAt' => null,
                'lastError' => null,
                'fireCount' => 0,
                'lastRuns' => [],
            ],
        ];
    }
    return ['version' => 1, 'jobs' => $jobs];
}

function mg_cron_load_raw(): array {
    $path = mg_cron_jobs_path();
    if (!is_file($path)) {
        return ['version' => 1, 'jobs' => []];
    }
    $raw = @file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return ['version' => 1, 'jobs' => []];
    }
    $decoded = json_decode($raw, true);
    $doc = mg_cron_normalize_jobs_document($decoded);
    // Auto-repair legacy flat-array files so the scheduler sees jobs again.
    if (is_array($decoded) && !isset($decoded['jobs']) && count($doc['jobs']) > 0) {
        mg_cron_save_raw($doc);
    }
    return $doc;
}

function mg_cron_save_raw(array $data): bool {
    $path = mg_cron_jobs_path();
    $data['version'] = 1;
    $data['jobs'] = array_values($data['jobs'] ?? []);
    return @file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false;
}

/**
 * @param callable(array):array $mutator receives full document, returns new document
 */
function mg_cron_with_lock(callable $mutator): array {
    $path = mg_cron_jobs_path();
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
    $fh = @fopen($path, 'c+');
    if ($fh === false) {
        return ['ok' => false, 'error' => 'Cannot open cron jobs file'];
    }
    try {
        if (!flock($fh, LOCK_EX)) {
            return ['ok' => false, 'error' => 'Cannot lock cron jobs file'];
        }
        $size = filesize($path);
        $raw = $size > 0 ? stream_get_contents($fh) : '';
        $data = ['version' => 1, 'jobs' => []];
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            $data = mg_cron_normalize_jobs_document($decoded);
        }
        $data['version'] = 1;
        $data['jobs'] = array_values($data['jobs']);
        $out = $mutator($data);
        if (!is_array($out) || !isset($out['jobs'])) {
            flock($fh, LOCK_UN);
            return ['ok' => false, 'error' => 'Invalid cron store mutation'];
        }
        $out['version'] = 1;
        $out['jobs'] = array_values($out['jobs']);
        ftruncate($fh, 0);
        rewind($fh);
        $written = fwrite($fh, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        fflush($fh);
        flock($fh, LOCK_UN);
        return ['ok' => $written !== false, 'data' => $out, 'error' => $written === false ? 'Write failed' : null];
    } finally {
        fclose($fh);
    }
}

function mg_cron_sanitize_name(string $name): string {
    $name = trim($name);
    $name = preg_replace('/[\r\n\x00]/', '', $name);
    if (strlen($name) > 160) {
        $name = substr($name, 0, 160);
    }
    return $name;
}

/** Canonical AI Heartbeat job id (inbox dedupe window). */
function mg_cron_heartbeat_job_id(): string {
    return 'd91900fbd8be4969922eb2dbb6c8b36d';
}

function mg_cron_is_heartbeat_job(array $job): bool {
    if (($job['id'] ?? '') === mg_cron_heartbeat_job_id()) {
        return true;
    }
    $name = strtolower(trim((string) ($job['name'] ?? '')));
    return $name !== '' && strpos($name, 'heartbeat') !== false;
}

/**
 * Unix time of the last successful inbox scan for heartbeat (0 if never).
 */
function mg_cron_heartbeat_last_inbox_check_at(array $job): int {
    $rt = isset($job['runtime']) && is_array($job['runtime']) ? $job['runtime'] : [];
    $hb = isset($rt['heartbeatInbox']) && is_array($rt['heartbeatInbox']) ? $rt['heartbeatInbox'] : [];
    if (isset($hb['lastCheckAt']) && (int) $hb['lastCheckAt'] > 0) {
        return (int) $hb['lastCheckAt'];
    }
    if (isset($rt['lastFiredAt']) && (int) $rt['lastFiredAt'] > 0) {
        return (int) $rt['lastFiredAt'];
    }

    return 0;
}

function mg_cron_heartbeat_job_timezone(array $job): DateTimeZone {
    $sched = isset($job['schedule']) && is_array($job['schedule']) ? $job['schedule'] : [];
    $tz = mg_cron_parse_timezone(isset($sched['timezone']) ? (string) $sched['timezone'] : '');
    if ($tz instanceof DateTimeZone) {
        return $tz;
    }

    return new DateTimeZone(date_default_timezone_get() ?: 'America/Chicago');
}

/**
 * Expand heartbeat prompt with a strict inbox time window and gmail_list since parameter.
 */
function mg_cron_build_heartbeat_message(array $job, int $nowTs): string {
    $payload = isset($job['payload']) && is_array($job['payload']) ? $job['payload'] : [];
    $base = trim((string) ($payload['message'] ?? ''));
    $tz = mg_cron_heartbeat_job_timezone($job);
    $sinceTs = mg_cron_heartbeat_last_inbox_check_at($job);
    if ($sinceTs <= 0 || $sinceTs >= $nowTs) {
        $sinceTs = max(0, $nowTs - 600);
    }
    $sinceLocal = (new DateTimeImmutable('@' . $sinceTs))->setTimezone($tz);
    $nowLocal = (new DateTimeImmutable('@' . $nowTs))->setTimezone($tz);
    $sinceIso = $sinceLocal->format('c');
    $nowIso = $nowLocal->format('c');
    $afterDate = $sinceLocal->format('Y/n/j');

    $window = <<<WINDOW
INBOX WINDOW (strict — do not report mail outside this range):
- Include only messages received AFTER {$sinceIso} and up to {$nowIso} ({$tz->getName()}).
- Last heartbeat inbox check unix: {$sinceTs}. Current run unix: {$nowTs}.
- Call gmail_list (or gmail_api list_emails) with label INBOX, maxResults 25, and since: {$sinceTs}.
  The tool filters by internalDate; do not widen the window with is:unread or newer_than unless since is omitted by error.
- Optional Gmail query hint (already applied by since): after:{$afterDate}
- If zero messages in that window, reply in one line: no new mail since last heartbeat.
- Do not repeat senders/subjects from earlier heartbeat runs unless they fall inside this window.

WINDOW;

    return $window . "\n" . $base;
}

function mg_cron_heartbeat_mark_inbox_checked(string $jobId, int $checkedAt): bool {
    $jobId = trim($jobId);
    if ($jobId === '' || $checkedAt <= 0) {
        return false;
    }
    $found = false;
    $res = mg_cron_with_lock(function (array $doc) use ($jobId, $checkedAt, &$found) {
        foreach ($doc['jobs'] as &$job) {
            if (!is_array($job) || ($job['id'] ?? '') !== $jobId) {
                continue;
            }
            if (!isset($job['runtime']) || !is_array($job['runtime'])) {
                $job['runtime'] = [];
            }
            if (!isset($job['runtime']['heartbeatInbox']) || !is_array($job['runtime']['heartbeatInbox'])) {
                $job['runtime']['heartbeatInbox'] = [];
            }
            $job['runtime']['heartbeatInbox']['lastCheckAt'] = $checkedAt;
            $job['updatedAt'] = time();
            $found = true;
            break;
        }
        unset($job);
        return $doc;
    });

    return $found && !empty($res['ok']);
}

function mg_cron_job_is_due(array $job, int $nowTs): bool {
    if (array_key_exists('enabled', $job) && $job['enabled'] === false) {
        return false;
    }
    $sched = isset($job['schedule']) && is_array($job['schedule']) ? $job['schedule'] : [];
    $kind = isset($sched['kind']) ? (string) $sched['kind'] : '';
    $rt = isset($job['runtime']) && is_array($job['runtime']) ? $job['runtime'] : [];

    if ($kind === 'at') {
        $atTs = isset($sched['atTs']) ? (int) $sched['atTs'] : 0;
        if ($atTs <= 0) {
            return false;
        }
        if (!empty($rt['atFired'])) {
            return false;
        }
        return $nowTs >= $atTs;
    }

    if ($kind === 'every') {
        $ms = isset($sched['everyMs']) ? (int) $sched['everyMs'] : 0;
        if ($ms < 5000) {
            return false;
        }
        $last = isset($rt['lastFiredAt']) ? (int) $rt['lastFiredAt'] : 0;
        $created = isset($job['createdAt']) ? (int) $job['createdAt'] : $nowTs;
        $anchor = $last > 0 ? $last : $created;
        return ($nowTs - $anchor) * 1000 >= $ms;
    }

    if ($kind === 'cron') {
        return mg_cron_cron_due_minute_key($job, $nowTs) !== null;
    }

    return false;
}

/**
 * Reserve a cron minute slot before a long agent run so overlapping ticks cannot double-fire.
 */
function mg_cron_claim_cron_minute(string $id, string $minuteKey): bool {
    $id = trim($id);
    $minuteKey = trim($minuteKey);
    if ($id === '' || $minuteKey === '') {
        return false;
    }
    $found = false;
    $res = mg_cron_with_lock(function (array $doc) use ($id, $minuteKey, &$found) {
        foreach ($doc['jobs'] as &$job) {
            if (!is_array($job) || ($job['id'] ?? '') !== $id) {
                continue;
            }
            if (!isset($job['runtime']) || !is_array($job['runtime'])) {
                $job['runtime'] = [];
            }
            $job['runtime']['lastCronMinuteKey'] = $minuteKey;
            $job['updatedAt'] = time();
            $found = true;
            break;
        }
        unset($job);
        return $doc;
    });
    return $found && !empty($res['ok']);
}

function mg_cron_apply_after_fire(array &$job, int $nowTs, ?string $cronMinuteKey = null): void {
    $sched = isset($job['schedule']) && is_array($job['schedule']) ? $job['schedule'] : [];
    $kind = isset($sched['kind']) ? (string) $sched['kind'] : '';
    if (!isset($job['runtime']) || !is_array($job['runtime'])) {
        $job['runtime'] = [];
    }
    $rt = &$job['runtime'];

    if ($kind === 'at') {
        $rt['atFired'] = true;
        $rt['lastFiredAt'] = $nowTs;
        if (!empty($sched['deleteAfterRun'])) {
            $job['_remove'] = true;
        } else {
            // One-shot: disable after a successful run (not recurring).
            $job['enabled'] = false;
        }
        return;
    }
    if ($kind === 'every') {
        $rt['lastFiredAt'] = $nowTs;
        return;
    }
    if ($kind === 'cron') {
        $minuteKey = trim((string) ($cronMinuteKey ?? ''));
        if ($minuteKey !== '') {
            $rt['lastCronMinuteKey'] = $minuteKey;
        } else {
            $tz = mg_cron_parse_timezone(isset($sched['timezone']) ? (string) $sched['timezone'] : '');
            if ($tz !== null) {
                $local = (new DateTimeImmutable('@' . $nowTs))->setTimezone($tz);
                $rt['lastCronMinuteKey'] = mg_cron_minute_key($local);
            }
        }
        $rt['lastFiredAt'] = $nowTs;
    }
}

function mg_cron_push_run_log(array &$job, bool $ok, string $summary): void {
    if (!isset($job['runtime']) || !is_array($job['runtime'])) {
        $job['runtime'] = [];
    }
    $runs = isset($job['runtime']['lastRuns']) && is_array($job['runtime']['lastRuns']) ? $job['runtime']['lastRuns'] : [];
    $runs[] = [
        'at' => gmdate('c'),
        'ok' => $ok,
        'summary' => mb_substr($summary, 0, 800),
    ];
    if (count($runs) > 8) {
        $runs = array_slice($runs, -8);
    }
    $job['runtime']['lastRuns'] = $runs;
    $job['runtime']['fireCount'] = (int) ($job['runtime']['fireCount'] ?? 0) + 1;
    if (!$ok) {
        $job['runtime']['lastError'] = mb_substr($summary, 0, 500);
    } else {
        $job['runtime']['lastError'] = null;
    }
}

/**
 * Add job. schedule: kind at|every|cron + fields.
 */
function mg_cron_add_job(array $def): array {
    $name = mg_cron_sanitize_name((string) ($def['name'] ?? ''));
    if ($name === '') {
        return ['ok' => false, 'error' => 'name is required'];
    }
    $message = isset($def['message']) ? trim((string) $def['message']) : '';
    if ($message === '') {
        return ['ok' => false, 'error' => 'message is required (agent prompt for this run)'];
    }
    if (strlen($message) > 32000) {
        return ['ok' => false, 'error' => 'message too long (max 32000 chars)'];
    }
    $kind = strtolower(trim((string) ($def['schedule_kind'] ?? $def['kind'] ?? '')));
    if (!in_array($kind, ['at', 'every', 'cron'], true)) {
        return ['ok' => false, 'error' => 'schedule_kind must be at, every, or cron'];
    }

    $schedule = ['kind' => $kind];
    $now = time();

    if ($kind === 'at') {
        $atStr = trim((string) ($def['at'] ?? ''));
        $atTs = mg_cron_parse_at_iso($atStr);
        if ($atTs === null) {
            return ['ok' => false, 'error' => 'Invalid at timestamp (use ISO 8601, e.g. 2026-03-21T15:30:00Z)'];
        }
        $schedule['at'] = $atStr;
        $schedule['atTs'] = $atTs;
        $schedule['deleteAfterRun'] = array_key_exists('delete_after_run', $def)
            ? (bool) $def['delete_after_run']
            : false;
    } elseif ($kind === 'every') {
        $everyMs = isset($def['every_ms']) ? (int) $def['every_ms'] : (isset($def['everyMs']) ? (int) $def['everyMs'] : 0);
        if ($everyMs < 5000 || $everyMs > 86400000 * 365) {
            return ['ok' => false, 'error' => 'every_ms must be between 5000 and 31536000000'];
        }
        $schedule['everyMs'] = $everyMs;
    } else {
        $cron = trim((string) ($def['cron'] ?? $def['cron_expression'] ?? ''));
        if ($cron === '' || !mg_cron_expression_valid($cron)) {
            return ['ok' => false, 'error' => 'cron must be a 5-field expression (minute hour dom month dow)'];
        }
        $schedule['cron'] = preg_replace('/\s+/', ' ', $cron);
        $tzName = trim((string) ($def['timezone'] ?? $def['tz'] ?? ''));
        if ($tzName === '') {
            $tzName = date_default_timezone_get() ?: 'UTC';
        }
        if (mg_cron_parse_timezone($tzName) === null) {
            return ['ok' => false, 'error' => 'Invalid timezone (IANA name, e.g. America/Chicago)'];
        }
        $schedule['timezone'] = $tzName;
    }

    $provider = isset($def['provider']) ? trim((string) $def['provider']) : '';
    $model = isset($def['model']) ? trim((string) $def['model']) : '';
    $temp = isset($def['temperature']) ? (float) $def['temperature'] : null;

    $job = [
        'id' => mg_cron_new_job_id(),
        'name' => $name,
        'enabled' => array_key_exists('enabled', $def) ? (bool) $def['enabled'] : true,
        'createdAt' => $now,
        'updatedAt' => $now,
        'schedule' => $schedule,
        'payload' => [
            'kind' => 'agentTurn',
            'message' => $message,
        ],
        'model' => [
            'provider' => $provider,
            'model' => $model,
            'temperature' => $temp,
        ],
        'runtime' => [
            'lastFiredAt' => null,
            'lastError' => null,
            'fireCount' => 0,
            'lastRuns' => [],
        ],
    ];

    $res = mg_cron_with_lock(function (array $doc) use ($job) {
        $doc['jobs'][] = $job;
        return $doc;
    });

    if (empty($res['ok'])) {
        return ['ok' => false, 'error' => $res['error'] ?? 'save failed'];
    }
    return ['ok' => true, 'job' => $job];
}

function mg_cron_remove_job(string $id): array {
    $id = trim($id);
    if ($id === '' || strlen($id) > 64) {
        return ['ok' => false, 'error' => 'invalid job id'];
    }
    $before = 0;
    $res = mg_cron_with_lock(function (array $doc) use ($id, &$before) {
        $before = count($doc['jobs']);
        $doc['jobs'] = array_values(array_filter($doc['jobs'], function ($j) use ($id) {
            return !is_array($j) || (($j['id'] ?? '') !== $id);
        }));
        return $doc;
    });
    if (empty($res['ok'])) {
        return ['ok' => false, 'error' => $res['error'] ?? 'save failed'];
    }
    $after = count($res['data']['jobs'] ?? []);
    if ($after === $before) {
        return ['ok' => false, 'error' => 'job not found'];
    }
    return ['ok' => true, 'removed' => $id];
}

function mg_cron_list_jobs(): array {
    $doc = mg_cron_load_raw();
    $out = [];
    foreach ($doc['jobs'] as $j) {
        if (!is_array($j)) {
            continue;
        }
        $jid = (string) ($j['id'] ?? '');
        $enabledFlag = !array_key_exists('enabled', $j) || $j['enabled'] !== false;
        $out[] = [
            'id' => $jid,
            'nodeId' => mg_cron_job_node_id($jid),
            'name' => $j['name'] ?? '',
            'title' => $j['name'] ?? '',
            'active' => $enabledFlag,
            'enabled' => $enabledFlag,
            'schedule' => $j['schedule'] ?? [],
            'createdAt' => $j['createdAt'] ?? null,
            'updatedAt' => $j['updatedAt'] ?? null,
            'runtime' => $j['runtime'] ?? [],
            'messagePreview' => mb_substr((string) (($j['payload']['message'] ?? '')), 0, 200),
        ];
    }
    return $out;
}

function mg_cron_find_job_by_id(string $id): ?array {
    $id = trim($id);
    foreach (mg_cron_load_raw()['jobs'] as $j) {
        if (is_array($j) && ($j['id'] ?? '') === $id) {
            return $j;
        }
    }
    return null;
}

function mg_cron_set_enabled(string $id, bool $enabled): array {
    $id = trim($id);
    if ($id === '') {
        return ['ok' => false, 'error' => 'invalid job id'];
    }
    $found = false;
    $res = mg_cron_with_lock(function (array $doc) use ($id, $enabled, &$found) {
        foreach ($doc['jobs'] as &$j) {
            if (!is_array($j) || ($j['id'] ?? '') !== $id) {
                continue;
            }
            $j['enabled'] = $enabled;
            $j['updatedAt'] = time();
            $found = true;
            break;
        }
        unset($j);
        return $doc;
    });
    if (empty($res['ok'])) {
        return ['ok' => false, 'error' => $res['error'] ?? 'save failed'];
    }
    if (!$found) {
        return ['ok' => false, 'error' => 'job not found'];
    }
    return ['ok' => true];
}

/**
 * Validate schedule fields (shared by add + update).
 *
 * @return array{ok:bool,schedule?:array,error?:string}
 */
function mg_cron_normalize_schedule_def(array $def): array {
    $kind = strtolower(trim((string) ($def['schedule_kind'] ?? $def['kind'] ?? '')));
    if (!in_array($kind, ['at', 'every', 'cron'], true)) {
        return ['ok' => false, 'error' => 'schedule_kind must be at, every, or cron'];
    }

    $schedule = ['kind' => $kind];

    if ($kind === 'at') {
        $atStr = trim((string) ($def['at'] ?? ''));
        $atTs = mg_cron_parse_at_iso($atStr);
        if ($atTs === null) {
            return ['ok' => false, 'error' => 'Invalid at timestamp (use ISO 8601, e.g. 2026-03-21T15:30:00Z)'];
        }
        $schedule['at'] = $atStr;
        $schedule['atTs'] = $atTs;
        if (array_key_exists('delete_after_run', $def)) {
            $schedule['deleteAfterRun'] = (bool) $def['delete_after_run'];
        }
    } elseif ($kind === 'every') {
        $everyMs = isset($def['every_ms']) ? (int) $def['every_ms'] : (isset($def['everyMs']) ? (int) $def['everyMs'] : 0);
        if ($everyMs < 5000 || $everyMs > 86400000 * 365) {
            return ['ok' => false, 'error' => 'every_ms must be between 5000 and 31536000000'];
        }
        $schedule['everyMs'] = $everyMs;
    } else {
        $cron = trim((string) ($def['cron'] ?? $def['cron_expression'] ?? ''));
        if ($cron === '' || !mg_cron_expression_valid($cron)) {
            return ['ok' => false, 'error' => 'cron must be a 5-field expression (minute hour dom month dow)'];
        }
        $schedule['cron'] = preg_replace('/\s+/', ' ', $cron);
        $tzName = trim((string) ($def['timezone'] ?? $def['tz'] ?? ''));
        if ($tzName === '') {
            $tzName = date_default_timezone_get() ?: 'UTC';
        }
        if (mg_cron_parse_timezone($tzName) === null) {
            return ['ok' => false, 'error' => 'Invalid timezone (IANA name, e.g. America/Chicago)'];
        }
        $schedule['timezone'] = $tzName;
    }

    return ['ok' => true, 'schedule' => $schedule];
}

/** Normalize a jobs/*.md slug (no path, no .md). */
function mg_cron_normalize_job_file_slug(string $slug): string {
    $slug = trim(str_replace('\\', '/', $slug));
    $slug = preg_replace('#^.*/#', '', $slug);
    $slug = preg_replace('/\.md$/i', '', $slug);
    $slug = preg_replace('/[\r\n\x00]/', '', $slug);
    return trim($slug);
}

/** True when a persisted cron job targets this jobs/*.md file. */
function mg_cron_job_links_job_file(array $job, string $jobSlug): bool {
    $base = mg_cron_normalize_job_file_slug($jobSlug);
    if ($base === '' || !is_array($job)) {
        return false;
    }
    $msg = (string) (($job['payload']['message'] ?? ''));
    if ($msg !== '') {
        if (stripos($msg, $base . '.md') !== false) {
            return true;
        }
        if (preg_match('/\b' . preg_quote($base, '/') . '\b/i', $msg)
            && (stripos($msg, 'job file') !== false || stripos($msg, 'jobs/') !== false || stripos($msg, 'execute') !== false)) {
            return true;
        }
    }
    $name = trim((string) ($job['name'] ?? ''));
    if ($name !== '') {
        $nameSlug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name));
        $nameSlug = trim($nameSlug, '-');
        $fileSlug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $base));
        if ($fileSlug !== '' && $nameSlug !== '') {
            if ($nameSlug === $fileSlug) {
                return true;
            }
            if (strlen($fileSlug) >= 8 && (strpos($nameSlug, $fileSlug) !== false || strpos($fileSlug, $nameSlug) !== false)) {
                return true;
            }
        }
    }
    return false;
}

/** Cron jobs whose agent prompt references this jobs/*.md slug. */
function mg_cron_find_jobs_for_job_file(string $jobSlug): array {
    $base = mg_cron_normalize_job_file_slug($jobSlug);
    if ($base === '') {
        return [];
    }
    $out = [];
    foreach (mg_cron_load_raw()['jobs'] as $j) {
        if (!is_array($j) || !mg_cron_job_links_job_file($j, $base)) {
            continue;
        }
        $jid = (string) ($j['id'] ?? '');
        $enabledFlag = !array_key_exists('enabled', $j) || $j['enabled'] !== false;
        $out[] = [
            'id' => $jid,
            'nodeId' => mg_cron_job_node_id($jid),
            'name' => $j['name'] ?? '',
            'enabled' => $enabledFlag,
            'schedule' => $j['schedule'] ?? [],
            'updatedAt' => $j['updatedAt'] ?? null,
            'runtime' => $j['runtime'] ?? [],
        ];
    }
    return $out;
}

/** Update schedule for an existing cron job (id). */
function mg_cron_update_schedule(string $id, array $def): array {
    $id = trim($id);
    if ($id === '' || strlen($id) > 64) {
        return ['ok' => false, 'error' => 'invalid job id'];
    }
    $norm = mg_cron_normalize_schedule_def($def);
    if (empty($norm['ok'])) {
        return ['ok' => false, 'error' => $norm['error'] ?? 'invalid schedule'];
    }
    $newSchedule = $norm['schedule'];
    $found = false;
    $res = mg_cron_with_lock(function (array $doc) use ($id, $newSchedule, &$found) {
        foreach ($doc['jobs'] as &$j) {
            if (!is_array($j) || ($j['id'] ?? '') !== $id) {
                continue;
            }
            $oldKind = isset($j['schedule']['kind']) ? (string) $j['schedule']['kind'] : '';
            $j['schedule'] = $newSchedule;
            $j['updatedAt'] = time();
            if (!isset($j['runtime']) || !is_array($j['runtime'])) {
                $j['runtime'] = [];
            }
            if ($oldKind !== ($newSchedule['kind'] ?? '')) {
                unset($j['runtime']['lastCronMinuteKey'], $j['runtime']['atFired']);
            }
            if (($newSchedule['kind'] ?? '') === 'cron') {
                unset($j['runtime']['lastCronMinuteKey']);
            }
            $found = true;
            break;
        }
        unset($j);
        return $doc;
    });
    if (empty($res['ok'])) {
        return ['ok' => false, 'error' => $res['error'] ?? 'save failed'];
    }
    if (!$found) {
        return ['ok' => false, 'error' => 'job not found'];
    }
    return ['ok' => true, 'id' => $id, 'schedule' => $newSchedule];
}
