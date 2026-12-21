<?php
declare(strict_types=1);

namespace Checks\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class BillingRulesChecks extends TestCase
{
    #[Test]
    public function usageAmountUsesDecimalPrecision(): void
    {
        $unitPrice = '0.10';
        $units = 3;
        self::assertSame('0.30', bcadd('0', bcmul((string) $units, $unitPrice, 4), 2));
        self::assertSame('9.70', bcsub('10.00', '0.30', 2));
    }

    #[Test]
    public function requestIdContract(): void
    {
        self::assertSame(1, preg_match('/^[A-Za-z0-9._:-]+$/', 'order_20261218:1'));
        self::assertSame(0, preg_match('/^[A-Za-z0-9._:-]+$/', 'unsafe value'));
    }
}
