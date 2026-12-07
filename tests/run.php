<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$scenarios = require __DIR__ . '/contract.php';
$failures = 0;
foreach ($scenarios as $name => $scenario) {
    try {
        $scenario(static function (mixed $expected, mixed $actual): void {
            if ($expected !== $actual) {
                throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
            }
        });
        echo "PASS $name\n";
    } catch (Throwable $e) {
        ++$failures;
        fwrite(STDERR, "FAIL $name: {$e->getMessage()}\n");
    }
}
echo count($scenarios) . " cases, $failures failures\n";
exit($failures === 0 ? 0 : 1);
