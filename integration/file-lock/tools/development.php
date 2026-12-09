<?php

declare(strict_types=1);

// Test the current Lock checkout with the published file adapter dependencies.
$root = dirname(__DIR__);
$manifest = json_decode(file_get_contents($root . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
$manifest['require-dev']['componenta/clock'] = '2.0.0';
$manifest['repositories'] = [
    ['type' => 'path', 'url' => '../..', 'options' => ['symlink' => true, 'versions' => ['componenta/lock' => '1.0.0']]],
];
$manifest['minimum-stability'] = 'stable';
$manifest['prefer-stable'] = true;
if (file_put_contents($root . '/composer.dev.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n") === false) {
    throw new RuntimeException('Cannot write development manifest.');
}
