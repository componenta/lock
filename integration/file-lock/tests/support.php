<?php

declare(strict_types=1);

/** A private disposable fixture; never follows links during cleanup. */
function withDirectory(Closure $test): void
{
    $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'componenta-lock-test-' . bin2hex(random_bytes(12));
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('Cannot create test directory.');
    }
    try {
        $test($directory);
    } finally {
        foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $entry) {
            if ($entry->isLink() || !$entry->isDir()) {
                unlink($entry->getPathname());
            } else {
                rmdir($entry->getPathname());
            }
        }
        rmdir($directory);
    }
}

function same(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

/** @param list<string> $arguments */
function child(array $arguments): string
{
    $process = proc_open([PHP_BINARY, ...$arguments], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start child process.');
    }
    fclose($pipes[0]);
    $deadline = hrtime(true) + 10_000_000_000;
    try {
        do {
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            if (hrtime(true) >= $deadline) {
                proc_terminate($process, 9);
                throw new RuntimeException('Child process timed out.');
            }
            usleep(1_000);
        } while (true);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        if ($status['exitcode'] !== 0 || $errors !== '' || $output === false) {
            throw new RuntimeException('Child process failed: ' . $status['exitcode'] . ' ' . $errors . ' ' . $output);
        }
        return trim($output);
    } finally {
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
    }
}
