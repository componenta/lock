<?php

declare(strict_types=1);

// Integrate the current Lock checkout and the unreleased unified File Lock.
// The path repository versions are fixture metadata, not released packages.
$root = dirname(__DIR__);
$native = getenv('COMPONENTA_FILE_LOCK_CHECKOUT') ?: dirname($root, 2) . '/.integration-native';
$native = realpath($native);
if ($native === false || !is_file($native . '/composer.json') || !is_file($native . '/src/FileLock.php')) {
    throw new RuntimeException('Set COMPONENTA_FILE_LOCK_CHECKOUT to the unified file-lock source checkout.');
}
$nativeManifest = json_decode(file_get_contents($native . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
if (($nativeManifest['name'] ?? null) !== 'componenta/file-lock' || is_file($native . '/src/LockMode.php')) {
    throw new RuntimeException('Expected unified File Lock without its own mode enum.');
}
$manifest = json_decode(file_get_contents($root . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
$manifest['require-dev']['componenta/clock'] = '2.0.0';
$manifest['repositories'] = [
    ['type' => 'path', 'url' => '../..', 'options' => ['symlink' => true, 'versions' => ['componenta/lock' => '1.0.0']]],
    ['type' => 'path', 'url' => str_replace('\\', '/', $native), 'options' => ['symlink' => false, 'versions' => ['componenta/file-lock' => '2.0.0']]],
];
$manifest['minimum-stability'] = 'stable';
$manifest['prefer-stable'] = true;
if (file_put_contents($root . '/composer.dev.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n") === false) {
    throw new RuntimeException('Cannot write development manifest.');
}
