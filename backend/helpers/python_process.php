<?php

declare(strict_types=1);

final class ClimaPythonProcessException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('A bounded Python process could not complete.');
    }
}

/** Run a fixed argument-list command with bounded input, output, and execution time. */
function climaRunBoundedProcess(
    array $command,
    string $input,
    int $timeoutSeconds,
    int $maxInputBytes,
    int $maxOutputBytes,
    ?string $workingDirectory = null
): string {
    if (
        !$command || !array_is_list($command) ||
        count(array_filter($command, 'is_string')) !== count($command) ||
        $timeoutSeconds < 1 || $maxInputBytes < 1 || $maxOutputBytes < 1
    ) {
        throw new ClimaPythonProcessException('invalid_configuration');
    }
    if (strlen($input) > $maxInputBytes) {
        throw new ClimaPythonProcessException('input_limit');
    }
    if (!function_exists('proc_open')) {
        throw new ClimaPythonProcessException('unavailable');
    }

    $process = @proc_open(
        $command,
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $workingDirectory
    );
    if (!is_resource($process)) {
        throw new ClimaPythonProcessException('start');
    }

    $stdout = '';
    $stderr = '';
    $inputOffset = 0;
    $inputLength = strlen($input);
    $stdinOpen = true;
    $observedExitCode = null;
    $failureReason = null;
    $startedAt = microtime(true);

    try {
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }

        while (true) {
            if (microtime(true) - $startedAt >= $timeoutSeconds) {
                $failureReason = 'timeout';
                @proc_terminate($process, 9);
                break;
            }

            if ($stdinOpen && $inputOffset >= $inputLength) {
                fclose($pipes[0]);
                $stdinOpen = false;
            }

            $readPipes = [];
            foreach ([1, 2] as $index) {
                if (is_resource($pipes[$index]) && !feof($pipes[$index])) {
                    $readPipes[] = $pipes[$index];
                }
            }
            $writePipes = $stdinOpen ? [$pipes[0]] : [];
            if ($readPipes || $writePipes) {
                $exceptPipes = null;
                $changed = @stream_select($readPipes, $writePipes, $exceptPipes, 0, 100000);
                if ($changed === false) {
                    $failureReason = 'stream_error';
                    @proc_terminate($process, 9);
                    break;
                }
            } else {
                usleep(10000);
            }

            foreach ($readPipes as $pipe) {
                $remaining = $maxOutputBytes + 1 - strlen($stdout) - strlen($stderr);
                if ($remaining <= 0) {
                    $failureReason = 'output_limit';
                    @proc_terminate($process, 9);
                    break 2;
                }

                $chunk = @fread($pipe, min(8192, $remaining));
                if (!is_string($chunk)) {
                    $failureReason = 'stream_error';
                    @proc_terminate($process, 9);
                    break 2;
                }
                if ($pipe === $pipes[1]) {
                    $stdout .= $chunk;
                } else {
                    $stderr .= $chunk;
                }
                if (strlen($stdout) + strlen($stderr) > $maxOutputBytes) {
                    $failureReason = 'output_limit';
                    @proc_terminate($process, 9);
                    break 2;
                }
            }

            foreach ($writePipes as $pipe) {
                $chunk = substr($input, $inputOffset, 8192);
                if ($chunk === '') {
                    fclose($pipes[0]);
                    $stdinOpen = false;
                    break;
                }

                $written = @fwrite($pipe, $chunk);
                if (!is_int($written) || $written < 0) {
                    $failureReason = 'input_error';
                    @proc_terminate($process, 9);
                    break 2;
                }
                $inputOffset += $written;
            }

            $status = @proc_get_status($process);
            if (!is_array($status)) {
                $failureReason = 'process_error';
                @proc_terminate($process, 9);
                break;
            }
            if (!$status['running']) {
                if (is_int($status['exitcode']) && $status['exitcode'] >= 0) {
                    $observedExitCode = $status['exitcode'];
                }
                if ($stdinOpen) {
                    fclose($pipes[0]);
                    $stdinOpen = false;
                }
                if (feof($pipes[1]) && feof($pipes[2])) {
                    break;
                }
            }
        }
    } finally {
        if ($failureReason !== null) {
            @proc_terminate($process, 9);
        }
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $closedExitCode = proc_close($process);
    }

    if ($failureReason !== null) {
        throw new ClimaPythonProcessException($failureReason);
    }

    $exitCode = $observedExitCode ?? $closedExitCode;
    if ($exitCode !== 0) {
        throw new ClimaPythonProcessException('exit');
    }

    return $stdout;
}
