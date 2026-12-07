<?php

declare(strict_types=1);

// Generate an explicit development root without pretending the dependencies are tagged.
$root = dirname(__DIR__);
$manifest = json_decode(file_get_contents($root . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
$manifest['require']['componenta/file-lock'] = 'dev-main#c4c69af3a4603d62d259b1fe293724354bdb4f90';
$manifest['require']['componenta/lock'] = 'dev-main';
$manifest['require-dev']['componenta/clock'] = 'dev-refactor/monotonic-standalone-clock-2026-11-29#155f2d68490f7c3c276502dfcebd7a6642541903';
$manifest['repositories'] = [
    ['type' => 'path', 'url' => '../..', 'options' => ['symlink' => true, 'versions' => ['componenta/lock' => 'dev-main']]],
    ['type' => 'vcs', 'url' => 'https://github.com/componenta/file-lock.git'],
    ['type' => 'vcs', 'url' => 'https://github.com/componenta/clock.git'],
];
$manifest['minimum-stability'] = 'stable';
$manifest['prefer-stable'] = true;
if (file_put_contents($root . '/composer.dev.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n") === false) {
    throw new RuntimeException('Cannot write development manifest.');
}
