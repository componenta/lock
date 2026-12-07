<?php

declare(strict_types=1);

$root = dirname(__DIR__);
if (is_file($root . '/vendor/autoload.php')) {
    require_once $root . '/vendor/autoload.php';
    return;
}
$lock = getenv('COMPONENTA_LOCK_SRC');
$fileLock = getenv('COMPONENTA_FILE_LOCK_SRC');
if (!is_string($lock) || $lock === '') {
    $lock = dirname($root, 2) . '/src';
}
if (!is_string($fileLock) || $fileLock === '' || !is_dir($fileLock)) {
    throw new RuntimeException('Set COMPONENTA_FILE_LOCK_SRC to the actual componenta/file-lock source checkout.');
}
spl_autoload_register(static function (string $class) use ($root, $lock, $fileLock): void {
    foreach (['Componenta\\Lock\\File\\' => $root . '/src', 'Componenta\\Lock\\' => $lock, 'Componenta\\Stdlib\\' => $fileLock] as $prefix => $source) {
        if (str_starts_with($class, $prefix)) {
            $path = $source . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($path)) {
                require_once $path;
            }
            return;
        }
    }
});
