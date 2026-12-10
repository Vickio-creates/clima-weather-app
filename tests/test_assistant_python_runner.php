<?php

declare(strict_types=1);

require_once __DIR__ . '/../backend/helpers/assistant_python.php';

function pythonRunnerCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectProcessFailure(callable $callback, string $reason, string $message): void
{
    try {
        $callback();
    } catch (ClimaPythonProcessException $error) {
        pythonRunnerCheck($error->reason === $reason, $message . ' (unexpected failure type)');
        pythonRunnerCheck(
            !str_contains($error->getMessage(), 'private') && !str_contains($error->getMessage(), 'traceback'),
            $message . ' (internal process detail was exposed)'
        );
        return;
    }
    throw new RuntimeException($message . ' (failure was not detected)');
}

function expectAssistantOutputFailure(string $output, string $message): void
{
    try {
        climaAssistantDecodePythonOutput($output);
    } catch (RuntimeException) {
        return;
    }
    throw new RuntimeException($message);
}

if (!function_exists('proc_open')) {
    throw new RuntimeException('The local PHP test runtime does not provide proc_open.');
}

$echoCommand = [
    PHP_BINARY,
    '-r',
    '$input = stream_get_contents(STDIN); echo json_encode(["input" => $input], JSON_UNESCAPED_UNICODE);',
];
$unicodeOutput = climaRunBoundedProcess($echoCommand, 'Klaipėda', 3, 128, 4096);
$unicodeResult = json_decode($unicodeOutput, true, 16, JSON_THROW_ON_ERROR);
pythonRunnerCheck(($unicodeResult['input'] ?? null) === 'Klaipėda', 'Structured stdin preserves Unicode input.');

$structuredOutput = climaAssistantDecodePythonOutput(json_encode([
    'reply' => 'Wear a warm jacket.',
    'intent' => 'clothing',
    'recommendation_cards' => [[
        'category' => 'clothing',
        'location_context' => ['city' => 'Klaipėda'],
        'items' => [['title' => 'Warm jacket']],
    ]],
    'weather_summary' => ['condition' => 'Clouds'],
], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
pythonRunnerCheck(
    is_array($structuredOutput['recommendation_cards'][0]['location_context'] ?? null) &&
    is_array($structuredOutput['recommendation_cards'][0]['items'][0] ?? null) &&
    is_array($structuredOutput['weather_summary'] ?? null),
    'Structured Assistant metadata remains compatible with PHP array-based validators.'
);

$assistantResult = runPythonAssistantEngine([
    'prompt' => 'Thanks!',
    'location' => ['available' => false, 'city' => '', 'display' => ''],
    'weather' => ['available' => false],
    'forecast' => [],
    'locationLocalDate' => null,
    'user' => [
        'name' => 'Test User',
        'activity' => 'Walking',
        'preferences' => ['assistantTone' => []],
    ],
    'history' => [],
], 5);
pythonRunnerCheck(
    ($assistantResult['intent'] ?? null) === 'acknowledgment' &&
    is_string($assistantResult['reply'] ?? null) && $assistantResult['reply'] !== '',
    'The real deterministic Assistant engine retains its intent/reply response contract.'
);

$exitCommand = [PHP_BINARY, '-r', 'fwrite(STDERR, "private process detail"); exit(7);'];
expectProcessFailure(
    fn () => climaRunBoundedProcess($exitCommand, '', 3, 128, 4096),
    'exit',
    'A non-zero process exit is rejected without returning stderr'
);

$timeoutCommand = [PHP_BINARY, '-r', 'usleep(3000000);'];
expectProcessFailure(
    fn () => climaRunBoundedProcess($timeoutCommand, '', 1, 128, 4096),
    'timeout',
    'A stalled process is terminated at its deadline'
);

$largeOutputCommand = [PHP_BINARY, '-r', 'echo str_repeat("x", 100000);'];
expectProcessFailure(
    fn () => climaRunBoundedProcess($largeOutputCommand, '', 5, 128, 1024),
    'output_limit',
    'Excessive combined process output terminates the child'
);

expectProcessFailure(
    fn () => climaRunBoundedProcess($echoCommand, str_repeat('x', 129), 3, 128, 4096),
    'input_limit',
    'Oversized subprocess input is rejected before execution'
);

expectAssistantOutputFailure('{malformed', 'Malformed Python JSON is rejected.');
expectAssistantOutputFailure('[]', 'A JSON array cannot replace the Assistant response object.');
expectAssistantOutputFailure(
    json_encode(['reply' => '', 'intent' => 'acknowledgment'], JSON_THROW_ON_ERROR),
    'An empty reply is rejected.'
);
expectAssistantOutputFailure(
    json_encode(['reply' => 'Thanks!', 'intent' => 'unexpected intent'], JSON_THROW_ON_ERROR),
    'An invalid intent identifier is rejected.'
);

echo "Assistant Python runner security tests passed.\n";
