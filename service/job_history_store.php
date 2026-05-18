<?php
/**
 * Persisted background job run history (per-day index under runtime/job-history/).
 */

function mg_job_history_dir(): string {
    $dir = dirname(__FILE__) . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'job-history';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }

    return $dir;
}

function mg_job_history_responses_dir(): string {
    $dir = mg_job_history_dir() . DIRECTORY_SEPARATOR . 'responses';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }

    return $dir;
}

function mg_job_history_index_path(): string {
    return mg_job_history_dir() . DIRECTORY_SEPARATOR . 'index.json';
}

function mg_job_history_response_path(string $id): string {
    $safe = preg_replace('/[^a-zA-Z0-9_\-]/', '', $id);

    return mg_job_history_responses_dir() . DIRECTORY_SEPARATOR . $safe . '.txt';
}

function mg_job_history_read_index(): array {
    $path = mg_job_history_index_path();
    if (!is_file($path)) {
        return ['entries' => []];
    }
    $raw = @file_get_contents($path);
    if (!is_string($raw) || trim($raw) === '') {
        return ['entries' => []];
    }
    $j = json_decode($raw, true);
    if (!is_array($j) || !isset($j['entries']) || !is_array($j['entries'])) {
        return ['entries' => []];
    }

    return $j;
}

function mg_job_history_write_index(array $doc): bool {
    if (!isset($doc['entries']) || !is_array($doc['entries'])) {
        $doc['entries'] = [];
    }
    $json = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }

    return file_put_contents(mg_job_history_index_path(), $json . "\n", LOCK_EX) !== false;
}

function mg_job_history_today_key(?string $tz = null): string {
    $tzName = $tz !== null && trim($tz) !== '' ? trim($tz) : 'America/Chicago';
    try {
        $dt = new DateTime('now', new DateTimeZone($tzName));
    } catch (Exception $e) {
        $dt = new DateTime('now');
    }

    return $dt->format('Y-m-d');
}

function mg_job_history_entry_started_on(array $entry, string $todayKey, ?string $tz = null): bool {
    $tzName = $tz !== null && trim($tz) !== '' ? trim($tz) : 'America/Chicago';
    try {
        $zone = new DateTimeZone($tzName);
    } catch (Exception $e) {
        $zone = new DateTimeZone('UTC');
    }

    foreach (['startedAt', 'finishedAt'] as $field) {
        $raw = trim((string) ($entry[$field] ?? ''));
        if ($raw === '') {
            continue;
        }
        if (strpos($raw, $todayKey) === 0) {
            return true;
        }
        try {
            $dt = new DateTimeImmutable($raw);
            if ($dt->setTimezone($zone)->format('Y-m-d') === $todayKey) {
                return true;
            }
        } catch (Exception $e) {
            continue;
        }
    }

    return false;
}

/**
 * @param array<string, mixed> $entry
 */
function mg_job_history_record(array $entry): array {
    $id = trim((string) ($entry['id'] ?? ''));
    if ($id === '') {
        $id = 'jh_' . bin2hex(random_bytes(8));
    }
    $id = preg_replace('/[^a-zA-Z0-9_\-]/', '', $id) ?: ('jh_' . bin2hex(random_bytes(6)));

    $response = isset($entry['response']) ? (string) $entry['response'] : '';
    unset($entry['response']);
    if ($response !== '') {
        @file_put_contents(mg_job_history_response_path($id), $response, LOCK_EX);
        $entry['hasResponse'] = true;
        $entry['responseChars'] = strlen($response);
        $plain = preg_replace('/\s+/', ' ', strip_tags($response));
        $entry['responsePreview'] = mb_substr(trim((string) $plain), 0, 220);
    } else {
        $entry['hasResponse'] = false;
        $entry['responsePreview'] = '';
    }

    $entry['id'] = $id;
    $entry['finishedAt'] = trim((string) ($entry['finishedAt'] ?? '')) ?: gmdate('c');
    if (empty($entry['startedAt'])) {
        $entry['startedAt'] = $entry['finishedAt'];
    }

    $doc = mg_job_history_read_index();
    $entries = $doc['entries'];
    // Replace prior row with the same id (cron daemon + UI poll can both record).
    $entries = array_values(array_filter($entries, function ($row) use ($id) {
        return !is_array($row) || (string) ($row['id'] ?? '') !== $id;
    }));
    array_unshift($entries, $entry);
    if (count($entries) > 400) {
        $entries = array_slice($entries, 0, 400);
    }
    $doc['entries'] = $entries;
    if (!mg_job_history_write_index($doc)) {
        return ['ok' => false, 'error' => 'Could not save job history'];
    }

    return ['ok' => true, 'id' => $id, 'entry' => $entry];
}

/**
 * Persist a scheduled cron run (heartbeat, etc.) for the Recent Jobs panel.
 *
 * @param array<string, mixed> $job
 * @param array<string, mixed> $resultForUi ok, assistantContent, summary, error, cronPrompt, jobName, requestId
 */
function mg_job_history_record_cron_run(array $job, array $resultForUi, int $startedAt, int $finishedAt): void {
    $requestId = trim((string) ($resultForUi['requestId'] ?? ''));
    if ($requestId === '') {
        return;
    }
    $jobId = trim((string) ($job['id'] ?? ''));
    $displayTitle = trim((string) ($resultForUi['jobName'] ?? $job['name'] ?? 'Scheduled job'));
    if ($displayTitle === '') {
        $displayTitle = 'Scheduled job';
    }
    $ok = !empty($resultForUi['ok']);
    $response = trim((string) ($resultForUi['assistantContent'] ?? ''));
    if ($response === '' && !empty($resultForUi['summary'])) {
        $response = trim((string) $resultForUi['summary']);
    }
    if (!$ok && $response === '' && !empty($resultForUi['error'])) {
        $response = '## Cron run failed' . "\n\n" . trim((string) $resultForUi['error']);
    }
    $promptPreview = trim((string) ($resultForUi['cronPrompt'] ?? ''));
    if ($promptPreview === '') {
        $payload = isset($job['payload']) && is_array($job['payload']) ? $job['payload'] : [];
        $promptPreview = trim((string) ($payload['message'] ?? ''));
    }
    if (strlen($promptPreview) > 500) {
        $promptPreview = mb_substr($promptPreview, 0, 500);
    }

    $historyId = 'cron_' . preg_replace('/[^a-zA-Z0-9_\-]/', '_', $requestId);

    mg_job_history_record([
        'id' => $historyId,
        'name' => 'cron:' . ($jobId !== '' ? $jobId : $requestId),
        'displayTitle' => $displayTitle,
        'kind' => 'cron',
        'state' => $ok ? 'completed' : 'error',
        'statusText' => $ok
            ? (trim((string) ($resultForUi['summary'] ?? '')) ?: 'Scheduled run completed.')
            : (trim((string) ($resultForUi['error'] ?? $resultForUi['summary'] ?? '')) ?: 'Scheduled run failed.'),
        'startedAt' => gmdate('c', $startedAt > 0 ? $startedAt : $finishedAt),
        'finishedAt' => gmdate('c', $finishedAt > 0 ? $finishedAt : time()),
        'promptPreview' => $promptPreview !== '' ? $promptPreview : ('Scheduled cron: ' . $displayTitle),
        'stepsTotal' => 0,
        'stepsCompleted' => 0,
        'requestIds' => [$requestId],
        'cronJobId' => $jobId,
        'response' => $response,
    ]);
}

/**
 * @return array{ok:bool,date:string,entries:array<int,array<string,mixed>>}
 */
function mg_job_history_list_today(int $limit = 40, ?string $tz = null): array {
    $today = mg_job_history_today_key($tz);
    $doc = mg_job_history_read_index();
    $out = [];
    foreach ($doc['entries'] as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        if (!mg_job_history_entry_started_on($entry, $today, $tz)) {
            continue;
        }
        $row = $entry;
        unset($row['response']);
        $out[] = $row;
        if (count($out) >= max(1, min(100, $limit))) {
            break;
        }
    }

    return ['ok' => true, 'date' => $today, 'entries' => $out];
}

/**
 * @return array{ok:bool,entry?:array<string,mixed>,response?:string,error?:string}
 */
function mg_job_history_get(string $id): array {
    $id = preg_replace('/[^a-zA-Z0-9_\-]/', '', trim($id));
    if ($id === '') {
        return ['ok' => false, 'error' => 'id is required'];
    }
    $doc = mg_job_history_read_index();
    foreach ($doc['entries'] as $entry) {
        if (!is_array($entry) || (string) ($entry['id'] ?? '') !== $id) {
            continue;
        }
        $response = '';
        $path = mg_job_history_response_path($id);
        if (is_file($path)) {
            $response = (string) @file_get_contents($path);
        }

        return ['ok' => true, 'entry' => $entry, 'response' => $response];
    }

    return ['ok' => false, 'error' => 'History entry not found'];
}
