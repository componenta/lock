<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;

foreach (require __DIR__ . '/contract.php' as $name => $scenario) {
    test($name, static function () use ($scenario): void {
        $scenario(static function (mixed $expected, mixed $actual): void {
            Assert::assertSame($expected, $actual);
        });
    });
}
