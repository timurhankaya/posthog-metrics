<?php

// ADEM remote extension: verifies ADEM's Standard Webhooks signature, runs the job, writes the result to ADEM state.
// Settings come from ../.env (outside the web root): ADEM_URL, ADEM_SIGNING_SECRET, ADEM_CLIENT_ID,
// ADEM_CLIENT_SECRET, POSTHOG_HOST, POSTHOG_PROJECT_ID, POSTHOG_API_KEY.

declare(strict_types=1);

const METRIC_QUERY = "SELECT toString(toDate(now() - INTERVAL 1 DAY)), count(DISTINCT person_id) FROM events WHERE event = '\$pageview' AND timestamp >= toStartOfDay(now() - INTERVAL 1 DAY) AND timestamp < toStartOfDay(now())";
const STATE_KEY = 'daily.unique_visitors';

function env_file(string $path): array
{
    $values = [];
    foreach (is_readable($path) ? file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $line) {
        if ($line[0] === '#' || ! str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $values[trim($key)] = trim(trim($value), '"');
    }

    return $values;
}

function answer(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body);
    exit;
}

function verified(string $secret, string $id, string $timestamp, string $signatures, string $body): bool
{
    if (! str_starts_with($secret, 'whsec_') || ! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > 300) {
        return false;
    }
    $key = base64_decode(substr($secret, 6), true);
    $expected = 'v1,'.base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", (string) $key, true));
    foreach (explode(' ', $signatures) as $signature) {
        if (hash_equals($expected, $signature)) {
            return true;
        }
    }

    return false;
}

function http_json(string $method, string $url, array $headers, ?string $body, int $timeout = 5): array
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
        throw new RuntimeException("{$method} {$url} answered {$status}: ".substr((string) $response, 0, 200));
    }

    return json_decode((string) $response, true) ?? [];
}

$env = env_file(dirname(__DIR__).'/.env');
$body = (string) file_get_contents('php://input');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
    || ! verified($env['ADEM_SIGNING_SECRET'] ?? '', $_SERVER['HTTP_WEBHOOK_ID'] ?? '', $_SERVER['HTTP_WEBHOOK_TIMESTAMP'] ?? '', $_SERVER['HTTP_WEBHOOK_SIGNATURE'] ?? '', $body)) {
    answer(401, ['ok' => false, 'error' => 'signature']);
}

$call = json_decode($body, true);
if (($call['type'] ?? null) !== 'job' || ($call['key'] ?? null) !== 'pull-daily') {
    @mkdir(dirname(__DIR__).'/storage', 0700, true);
    @file_put_contents(dirname(__DIR__).'/storage/error.log', gmdate('c').' unknown call: '.substr(json_encode(['type' => $call['type'] ?? null, 'key' => $call['key'] ?? null, 'keys' => is_array($call) ? array_keys($call) : gettype($call)]), 0, 300).PHP_EOL, FILE_APPEND | LOCK_EX);
    answer(200, ['ok' => false, 'error' => 'unknown call']);
}

// Delivery is at least once: a call id already handled is answered ok without running again.
$seenFile = dirname(__DIR__).'/storage/seen.json';
$seen = is_readable($seenFile) ? (json_decode((string) file_get_contents($seenFile), true) ?: []) : [];
if (in_array($call['id'], $seen, true)) {
    answer(200, ['ok' => true]);
}

try {
    $result = http_json('POST', rtrim($env['POSTHOG_HOST'], '/')."/api/projects/{$env['POSTHOG_PROJECT_ID']}/query/",
        ['Authorization: Bearer '.$env['POSTHOG_API_KEY'], 'Content-Type: application/json'],
        json_encode(['query' => ['kind' => 'HogQLQuery', 'query' => METRIC_QUERY], 'name' => 'adem posthog-metrics']), 15);
    // The day is PostHog's own: "yesterday" in the project's timezone, not the server's.
    [$day, $value] = $result['results'][0] ?? [null, null];
    if (! is_string($day) || ! is_int($value)) {
        throw new RuntimeException('PostHog returned no number');
    }

    $token = http_json('POST', rtrim($env['ADEM_URL'], '/').'/oauth/token', ['Content-Type: application/json'],
        json_encode(['grant_type' => 'client_credentials', 'client_id' => $env['ADEM_CLIENT_ID'], 'client_secret' => $env['ADEM_CLIENT_SECRET'], 'scope' => 'extension:state.write']))['access_token'];

    http_json('PUT', rtrim($env['ADEM_URL'], '/').'/api/extensions/v1/state/'.STATE_KEY,
        ['Authorization: Bearer '.$token, 'Content-Type: application/json', 'Accept: application/json'],
        json_encode(['value' => ['value' => $value, 'day' => $day, 'invocation' => $call['id']]]));
} catch (Throwable $exception) {
    // The message names the failed step and its HTTP status, never a key or token.
    @mkdir(dirname(__DIR__).'/storage', 0700, true);
    @file_put_contents(dirname(__DIR__).'/storage/error.log', gmdate('c').' '.$call['id'].' '.substr($exception->getMessage(), 0, 500).PHP_EOL, FILE_APPEND | LOCK_EX);
    answer(200, ['ok' => false, 'error' => substr($exception->getMessage(), 0, 200)]);
}

$seen = array_slice([...$seen, $call['id']], -200);
@mkdir(dirname($seenFile), 0700, true);
file_put_contents($seenFile, json_encode($seen), LOCK_EX);

answer(200, ['ok' => true]);
