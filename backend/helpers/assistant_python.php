<?php

declare(strict_types=1);

require_once __DIR__ . '/python_process.php';

const CLIMA_ASSISTANT_PYTHON_INPUT_MAX_BYTES = 262144;
const CLIMA_ASSISTANT_PYTHON_OUTPUT_MAX_BYTES = 65536;

/** Execute the fixed Assistant engine and accept only its established response shape. */
function runPythonAssistantEngine(array $payload, int $timeoutSeconds = 5): array
{
    $scriptPath = realpath(__DIR__ . '/../python/assistant_engine.py');
    if (!is_string($scriptPath) || !is_file($scriptPath)) {
        throw new RuntimeException('Assistant engine is unavailable.');
    }

    try {
        $inputJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RuntimeException('Assistant input could not be prepared.');
    }
    if (strlen($inputJson) > CLIMA_ASSISTANT_PYTHON_INPUT_MAX_BYTES) {
        throw new RuntimeException('Assistant input exceeds its processing limit.');
    }

    $lastFailure = null;
    foreach (['python3', 'python'] as $pythonCommand) {
        try {
            $output = climaRunBoundedProcess(
                [$pythonCommand, '-B', $scriptPath],
                $inputJson,
                $timeoutSeconds,
                CLIMA_ASSISTANT_PYTHON_INPUT_MAX_BYTES,
                CLIMA_ASSISTANT_PYTHON_OUTPUT_MAX_BYTES,
                dirname($scriptPath)
            );
        } catch (ClimaPythonProcessException $error) {
            if (in_array($error->reason, ['timeout', 'output_limit', 'input_limit'], true)) {
                throw new RuntimeException('Assistant engine is temporarily unavailable.');
            }
            $lastFailure = $error;
            continue;
        }

        try {
            return climaAssistantDecodePythonOutput($output);
        } catch (RuntimeException $error) {
            $lastFailure = $error;
        }
    }

    throw new RuntimeException('Assistant engine is temporarily unavailable.', 0, $lastFailure);
}

/** Reject malformed or oversized output before it reaches history or the browser. */
function climaAssistantDecodePythonOutput(string $output): array
{
    if (strlen($output) > CLIMA_ASSISTANT_PYTHON_OUTPUT_MAX_BYTES) {
        throw new RuntimeException('Assistant output exceeds its processing limit.');
    }

    $trimmedOutput = ltrim($output);
    if ($trimmedOutput === '' || $trimmedOutput[0] !== '{') {
        throw new RuntimeException('Assistant output is invalid.');
    }

    try {
        // Decode nested JSON objects as associative arrays because PHP helpers validate
        // cards and weather snapshots using the same array-based response contract.
        $decoded = json_decode($output, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RuntimeException('Assistant output is invalid.');
    }
    if (!is_array($decoded) || array_is_list($decoded)) {
        throw new RuntimeException('Assistant output is invalid.');
    }

    $result = $decoded;
    if (
        !is_string($result['reply'] ?? null) || trim($result['reply']) === '' ||
        strlen($result['reply']) > 12000 ||
        !is_string($result['intent'] ?? null) ||
        !preg_match('/^[a-z_]{1,80}$/D', $result['intent'])
    ) {
        throw new RuntimeException('Assistant output is invalid.');
    }

    return $result;
}
