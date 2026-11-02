<?php

declare(strict_types=1);

const CLIMA_RATE_LIMIT_TEST_DEFAULT_MODE = 'run';
const CLIMA_RATE_LIMIT_TEST_TIMEOUT_SECONDS = 10;
const CLIMA_RATE_LIMIT_TEST_MINIMUM_WINDOW_REMAINING = 20;

final class ClimaRateLimitTestNoHttpResponse extends RuntimeException
{
}

/** Validate the run identifier before it is sent to the local harness. */
function climaRateLimitTestValidateRunId(string $runId): string
{
    if (!preg_match('/^[a-f0-9]{32}$/D', $runId)) {
        throw new InvalidArgumentException('The run ID must contain exactly 32 lowercase hexadecimal characters.');
    }

    return $runId;
}

/** Reserve an ephemeral TCP port on loopback for the temporary PHP server. */
function climaRateLimitTestFindLoopbackPort(): int
{
    $socket = @stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorMessage);

    if (!is_resource($socket)) {
        throw new RuntimeException('A local loopback port could not be reserved.');
    }

    $address = stream_socket_get_name($socket, false);
    fclose($socket);

    if (!is_string($address) || !preg_match('/^127\.0\.0\.1:([0-9]+)$/D', $address, $matches)) {
        throw new RuntimeException('The reserved loopback address was invalid.');
    }

    $port = (int) $matches[1];

    if ($port < 1 || $port > 65535) {
        throw new RuntimeException('The reserved loopback port was outside the valid range.');
    }

    return $port;
}

/** Start the harness with an explicit IPv4 loopback bind and no public listener. */
function climaRateLimitTestStartHarness(string $harnessPath, string $projectRoot): array
{
    if (!function_exists('proc_open')) {
        throw new RuntimeException('The local PHP process runner is unavailable.');
    }

    $port = climaRateLimitTestFindLoopbackPort();
    $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['file', $nullDevice, 'a'],
        2 => ['file', $nullDevice, 'a'],
    ];
    $process = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $port, $harnessPath],
        $descriptors,
        $pipes,
        $projectRoot
    );

    if (!is_resource($process)) {
        throw new RuntimeException('The local PHP test server could not be started.');
    }

    if (isset($pipes[0]) && is_resource($pipes[0])) {
        fclose($pipes[0]);
    }

    return [
        'process' => $process,
        'base_url' => 'http://127.0.0.1:' . $port,
    ];
}

/** Stop the temporary local server after cleanup has completed. */
function climaRateLimitTestStopHarness($process): void
{
    if (!is_resource($process)) {
        return;
    }

    $status = proc_get_status($process);

    if (is_array($status) && !empty($status['running'])) {
        proc_terminate($process);
    }

    proc_close($process);
}

/** Send one request only to the loopback harness and decode its HTTP JSON response. */
function climaRateLimitTestRequest(string $baseUrl, array $parameters): array
{
    $url = $baseUrl . '/?' . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'header' => "Accept: application/json\r\nConnection: close\r\n",
            'timeout' => CLIMA_RATE_LIMIT_TEST_TIMEOUT_SECONDS,
            'ignore_errors' => true,
        ],
    ]);
    $body = @file_get_contents($url, false, $context);
    $headers = $http_response_header ?? [];
    $status = null;

    foreach ($headers as $header) {
        if (preg_match('/^HTTP\/\S+\s+([0-9]{3})/', $header, $matches)) {
            $status = (int) $matches[1];
        }
    }

    if (!is_string($body) || !is_int($status)) {
        throw new ClimaRateLimitTestNoHttpResponse(
            'The local test harness has not accepted an HTTP connection yet.'
        );
    }

    try {
        $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        throw new RuntimeException(
            'The local test harness returned HTTP ' . $status . ' with a non-JSON body: ' . $body
        );
    }

    if (!is_array($payload)) {
        throw new RuntimeException(
            'The local test harness returned HTTP ' . $status . ' with an unexpected JSON body: ' . $body
        );
    }

    return [
        'status' => $status,
        'payload' => $payload,
        'body' => $body,
    ];
}

/** Wait for a loopback HTTP response before checking database-backed readiness. */
function climaRateLimitTestWaitForServer(string $baseUrl, string $runId, $process = null): void
{
    for ($attempt = 0; $attempt < 30; $attempt++) {
        if (is_resource($process)) {
            $processStatus = proc_get_status($process);

            if (!is_array($processStatus) || empty($processStatus['running'])) {
                throw new RuntimeException('The temporary PHP server stopped before accepting HTTP requests.');
            }
        }

        try {
            $response = climaRateLimitTestRequest($baseUrl, [
                'action' => 'health',
                'run_id' => $runId,
            ]);
        } catch (ClimaRateLimitTestNoHttpResponse $error) {
            usleep(100000);
            continue;
        }

        if ($response['status'] !== 200 || $response['payload'] !== ['success' => true, 'ready' => true]) {
            throw new RuntimeException(
                'Loopback server health check returned HTTP ' . $response['status'] .
                ' with response body: ' . $response['body']
            );
        }

        return;
    }

    throw new RuntimeException('The temporary PHP server did not accept loopback HTTP requests.');
}

/** Read the database-aligned window so a boundary cannot create a false result. */
function climaRateLimitTestWindow(string $baseUrl, string $endpoint, string $runId): array
{
    $response = climaRateLimitTestRequest($baseUrl, [
        'action' => 'window',
        'endpoint' => $endpoint,
        'run_id' => $runId,
    ]);

    if ($response['status'] !== 200 || ($response['payload']['success'] ?? false) !== true) {
        throw new RuntimeException(
            'Application readiness failed: HTTP ' . $response['status'] .
            ' with response body: ' . $response['body']
        );
    }

    return $response['payload'];
}

/** Check all 60 allowed requests and the first request that must be rejected. */
function climaRateLimitTestEndpoint(string $baseUrl, string $endpoint, string $runId): void
{
    $expectedWindowSeconds = $endpoint === 'weather' ? 600 : 60;
    $windowBefore = climaRateLimitTestWindow($baseUrl, $endpoint, $runId);

    if (
        ($windowBefore['limit'] ?? null) !== 60 ||
        ($windowBefore['window_seconds'] ?? null) !== $expectedWindowSeconds ||
        !is_int($windowBefore['seconds_remaining'] ?? null) ||
        $windowBefore['seconds_remaining'] < CLIMA_RATE_LIMIT_TEST_MINIMUM_WINDOW_REMAINING
    ) {
        throw new RuntimeException('The configured policy or remaining window time is unsuitable for this test.');
    }

    if ($endpoint === 'weather' && ($windowBefore['aggregate_limit'] ?? null) !== 300) {
        throw new RuntimeException('The configured weather aggregate policy did not match the expected value.');
    }

    for ($requestNumber = 1; $requestNumber <= 61; $requestNumber++) {
        $response = climaRateLimitTestRequest($baseUrl, [
            'action' => 'consume',
            'endpoint' => $endpoint,
            'run_id' => $runId,
        ]);

        if ($requestNumber <= 60) {
            if ($response['status'] !== 200 || $response['payload'] !== ['success' => true]) {
                throw new RuntimeException(
                    $endpoint . ' request ' . $requestNumber . ' was not allowed as expected.'
                );
            }
            continue;
        }

        $expectedPayload = $endpoint === 'weather'
            ? ['error' => 'Too many weather requests. Please try again later.']
            : [
                'success' => false,
                'message' => 'Too many location searches. Please try again shortly.',
            ];

        if ($response['status'] !== 429 || $response['payload'] !== $expectedPayload) {
            throw new RuntimeException(
                $endpoint . ' request 61 did not return the expected HTTP 429 JSON response.'
            );
        }
    }

    $windowAfter = climaRateLimitTestWindow($baseUrl, $endpoint, $runId);

    if (($windowAfter['window_start_epoch'] ?? null) !== ($windowBefore['window_start_epoch'] ?? null)) {
        throw new RuntimeException('The fixed-window boundary changed during the test; results are inconclusive.');
    }

    fwrite(STDOUT, $endpoint . ': requests 1-60 allowed; request 61 returned the expected HTTP 429 JSON.\n');
}

/** Ask the harness to delete only the scopes containing this run's identifier. */
function climaRateLimitTestCleanupRun(string $baseUrl, string $runId): int
{
    $response = climaRateLimitTestRequest($baseUrl, [
        'action' => 'cleanup',
        'run_id' => $runId,
    ]);

    if (
        $response['status'] !== 200 ||
        ($response['payload']['success'] ?? false) !== true ||
        !is_int($response['payload']['deleted_rows'] ?? null)
    ) {
        throw new RuntimeException('The test run counters could not be cleaned up.');
    }

    return $response['payload']['deleted_rows'];
}

/** Run an explicit recovery cleanup when a previous test process was interrupted. */
function climaRateLimitTestRunCleanup(string $harnessPath, string $projectRoot, string $runId): int
{
    $server = climaRateLimitTestStartHarness($harnessPath, $projectRoot);

    try {
        climaRateLimitTestWaitForServer($server['base_url'], $runId, $server['process']);
        return climaRateLimitTestCleanupRun($server['base_url'], $runId);
    } finally {
        climaRateLimitTestStopHarness($server['process']);
    }
}

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Run this test utility from the PHP CLI.\n");
    exit(2);
}

$projectRoot = dirname(__DIR__, 2);
$harnessPath = __DIR__ . '/rate_limit_http_harness.php';
$mode = $argv[1] ?? CLIMA_RATE_LIMIT_TEST_DEFAULT_MODE;

try {
    if ($mode === 'cleanup') {
        if (count($argv) !== 3) {
            throw new InvalidArgumentException(
                'Usage: php tests/manual/run_rate_limit_http_test.php cleanup RUN_ID'
            );
        }

        $runId = climaRateLimitTestValidateRunId($argv[2] ?? '');
        $deletedRows = climaRateLimitTestRunCleanup($harnessPath, $projectRoot, $runId);
        fwrite(STDOUT, 'Cleaned ' . $deletedRows . ' counter row(s) for run ' . $runId . ".\n");
        exit(0);
    }

    if ($mode !== 'run' || count($argv) > 2) {
        throw new InvalidArgumentException(
            'Usage: php tests/manual/run_rate_limit_http_test.php [run|cleanup RUN_ID]'
        );
    }

    $runId = bin2hex(random_bytes(16));
    fwrite(STDOUT, 'Test run ID: ' . $runId . "\n");
    fwrite(STDOUT, "Keep this ID if the process is interrupted so its test scopes can be cleaned safely.\n");
    fflush(STDOUT);

    $server = null;
    $testFailed = false;

    try {
        $server = climaRateLimitTestStartHarness($harnessPath, $projectRoot);
        climaRateLimitTestWaitForServer($server['base_url'], $runId, $server['process']);

        // Application readiness is checked separately so its real HTTP error is visible.
        climaRateLimitTestWindow($server['base_url'], 'weather', $runId);

        climaRateLimitTestEndpoint($server['base_url'], 'weather', $runId);
        climaRateLimitTestEndpoint($server['base_url'], 'location_search', $runId);
    } catch (Throwable $error) {
        $testFailed = true;
        fwrite(STDERR, 'Test failed: ' . $error->getMessage() . "\n");
    } finally {
        if (is_array($server) && is_resource($server['process'])) {
            try {
                climaRateLimitTestWaitForServer($server['base_url'], $runId, $server['process']);
                $deletedRows = climaRateLimitTestCleanupRun($server['base_url'], $runId);
                fwrite(STDOUT, 'Cleaned ' . $deletedRows . ' test counter row(s).'."\n");
            } catch (Throwable $cleanupError) {
                $testFailed = true;
                fwrite(STDERR, "Automatic cleanup failed. After restarting the local test server, run:\n");
                fwrite(STDERR, 'php tests/manual/run_rate_limit_http_test.php cleanup ' . $runId . "\n");
            }

            climaRateLimitTestStopHarness($server['process']);
        }
    }

    exit($testFailed ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, 'Test utility error: ' . $error->getMessage() . "\n");
    exit(2);
}
