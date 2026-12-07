<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/support.php';
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
}, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE | E_DEPRECATED | E_USER_DEPRECATED);
$cases = require __DIR__ . '/cases.php';
$failed = 0;
foreach ($cases as $name => $case) {
    try {
        withDirectory(static fn (string $directory) => $case(same(...), $directory));
        echo "PASS $name\n";
    } catch (Throwable $error) {
        ++$failed;
        fwrite(STDERR, "FAIL $name: $error\n");
        if (in_array('--fail-fast', $argv, true)) { exit(1); }
    }
}
printf("%d cases, %d failures\n", count($cases), $failed);
exit($failed === 0 && $cases !== [] ? 0 : 1);
