<?php

declare(strict_types=1);

$directory = getenv('LOCK_QUALITY_COVERAGE_DIRECTORY');
$source = getenv('LOCK_QUALITY_COVERAGE_SOURCE');
if (!is_string($directory) || !is_dir($directory) || !is_string($source) || !is_dir($source)
    || !function_exists('xdebug_start_code_coverage')) {
    throw new RuntimeException('An explicit private report directory, source and Xdebug are required.');
}
$prefix = rtrim($source, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
xdebug_set_filter(XDEBUG_FILTER_CODE_COVERAGE, XDEBUG_PATH_INCLUDE, [$prefix]);
xdebug_start_code_coverage();
register_shutdown_function(static function () use ($directory, $prefix): void {
    $data = array_filter(xdebug_get_code_coverage(), static fn (string $file): bool => str_starts_with($file, $prefix), ARRAY_FILTER_USE_KEY);
    $name = tempnam($directory, 'hits-');
    if ($name === false) {
        throw new RuntimeException('Cannot allocate coverage report.');
    }
    $json = json_encode((object) $data, JSON_THROW_ON_ERROR);
    if (file_put_contents($name, $json) !== strlen($json)) {
        throw new RuntimeException('Cannot write coverage report.');
    }
});
