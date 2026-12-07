<?php

declare(strict_types=1);

namespace Componenta\Lock\File\Tests\Mutation;

use PHPUnit\Framework\TestCase;

final class ContractSuite extends TestCase
{
    public function testContracts(): void
    {
        require_once dirname(__DIR__) . '/support.php';
        $cases = require dirname(__DIR__) . '/cases.php';
        self::assertNotEmpty($cases);
        foreach ($cases as $case) {
            \withDirectory(static function (string $directory) use ($case): void {
                $case(static function (mixed $expected, mixed $actual): void {
                    self::assertSame($expected, $actual);
                }, $directory);
            });
        }
    }
}
