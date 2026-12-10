<?php

declare(strict_types=1);

$clockSource = getenv('COMPONENTA_CLOCK_SRC');
$clockSource = realpath($clockSource === false ? dirname(__DIR__) . '/vendor/componenta/clock/src' : $clockSource);
if ($clockSource === false || !is_file($clockSource . '/MonotonicClockInterface.php')) {
    throw new RuntimeException('Expected an installed or explicitly supplied Clock source directory.');
}

spl_autoload_register(static function (string $class) use ($clockSource): void {
    $prefix = 'Componenta\\Clock\\';
    if (str_starts_with($class, $prefix)) {
        $file = $clockSource . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

spl_autoload_register(static function (string $class): void {
    $prefix = 'Componenta\\Lock\\';
    if (str_starts_with($class, $prefix)) {
        $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

require_once __DIR__ . '/Timing.php';
