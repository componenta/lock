<?php

declare(strict_types=1);

namespace Componenta\Lock\Tests\Mutation;

use PHPUnit\Framework\TestCase;

final class ContractSuite extends TestCase
{
    public function testContracts(): void
    {
        $cases = require dirname(__DIR__) . '/contract.php';
        self::assertNotEmpty($cases);
        foreach ($cases as $case) {
            $case(static function (mixed $expected, mixed $actual): void {
                self::assertSame($expected, $actual);
            });
        }
    }
}
