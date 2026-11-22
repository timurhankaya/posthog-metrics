<?php

// ADEM runner extension: ADEM's runner starts `php run.php` in a fresh container with the call on stdin and
// the bound secrets plus ADEM_URL and ADEM_EXTENSION_TOKEN in the environment. Prints the answer on stdout.

declare(strict_types=1);

const METRIC_QUERY = "SELECT toString(toDate(now() - INTERVAL 1 DAY)), count(DISTINCT person_id) FROM events WHERE event = '\$pageview' AND timestamp >= toStartOfDay(now() - INTERVAL 1 DAY) AND timestamp < toStartOfDay(now())";
const STATE_KEY = 'daily.unique_visitors';

function answer(bool $ok, ?string $error = null): never
{
    echo json_encode($error === null ? ['ok' => $ok] : ['ok' => $ok, 'error' => $error]);
    exit(0);
}

function http_json(string $method, string $url, array $headers, ?string $body, int $timeout = 10): array
{
    $curl = curl_init($url);
    // Options are added by key: spreading an int-keyed array renumbers the keys and drops the option.
    $options = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => $timeout,
    ];
    if ($body !== null) {
        $options[CURLOPT_POSTFIELDS] = $body;
    }
    curl_setopt_array($curl, $options);
    $response = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    if ($response === false || $status < 200 || $status >= 300) {
        throw new RuntimeException("{$method} ".parse_url($url, PHP_URL_PATH)." answered {$status}");
    }

    return json_decode((string) $response, true) ?? [];
}

$call = json_decode((string) stream_get_contents(STDIN), true);
$adem = rtrim((string) getenv('ADEM_URL'), '/').'/api/extensions/v1/state/'.STATE_KEY;
$auth = ['Authorization: Bearer '.getenv('ADEM_EXTENSION_TOKEN'), 'Content-Type: application/json', 'Accept: application/json'];

if (($call['type'] ?? null) === 'tool' && ($call['key'] ?? null) === 'daily-pageviews') {
    try {
        $stored = http_json('GET', $adem, $auth, null)['data']['value'] ?? [];
    } catch (RuntimeException $missing) {
        answer(false, 'no value stored yet: '.substr($missing->getMessage(), 0, 150));
    }
    if (! is_int($stored['value'] ?? null)) {
        answer(false, 'no value stored yet');
    }
    echo json_encode(['ok' => true, 'output' => ['day' => $stored['day'] ?? null, 'unique_visitors' => $stored['value']]]);
    exit(0);
}

if (($call['type'] ?? null) !== 'job' || ($call['key'] ?? null) !== 'pull-daily') {
    answer(false, 'unknown call');
}

try {
    // Delivery is at least once: a call already written to state is answered ok without running again.
    try {
        if ((http_json('GET', $adem, $auth, null)['data']['value']['invocation'] ?? null) === $call['id']) {
            answer(true);
        }
    } catch (RuntimeException $missing) {
        // No state yet.
    }

    $result = http_json('POST', rtrim((string) getenv('POSTHOG_HOST'), '/').'/api/projects/'.getenv('POSTHOG_PROJECT_ID').'/query/',
        ['Authorization: Bearer '.getenv('POSTHOG_API_KEY'), 'Content-Type: application/json'],
        json_encode(['query' => ['kind' => 'HogQLQuery', 'query' => METRIC_QUERY], 'name' => 'adem posthog-metrics']), 15);
    // The day is PostHog's own: "yesterday" in the project's timezone, not the container's.
    [$day, $value] = $result['results'][0] ?? [null, null];
    if (! is_string($day) || ! is_int($value)) {
        throw new RuntimeException('PostHog returned no number');
    }

    http_json('PUT', $adem, $auth, json_encode(['value' => ['value' => $value, 'day' => $day, 'invocation' => $call['id']]]));
} catch (Throwable $exception) {
    // The message names the failed step and its HTTP status, never a key or token.
    answer(false, substr($exception->getMessage(), 0, 200));
}

answer(true);
