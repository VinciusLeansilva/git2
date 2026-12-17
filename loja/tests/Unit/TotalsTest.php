<?php

declare(strict_types=1);

namespace Loja\Tests\Unit;

use Loja\Domain\Totals;
use PHPUnit\Framework\TestCase;

final class TotalsTest extends TestCase
{
    private array $lines = [
        ['unit_price_cents' => 5000, 'quantity' => 2],
        ['unit_price_cents' => 1990, 'quantity' => 1],
    ];

    public function testSubtotalAndShipping(): void
    {
        $t = Totals::compute($this->lines, null, 1890, false, 5);
        $this->assertSame(11990, $t['subtotal']);
        $this->assertSame(0, $t['discount']);
        $this->assertSame(0, $t['pix_discount']);
        $this->assertSame(1890, $t['shipping']);
        $this->assertSame(13880, $t['total']);
    }

    public function testPercentCouponThenPixDiscountExcludesShipping(): void
    {
        $t = Totals::compute($this->lines, ['type' => 'percent', 'value' => 10], 1890, true, 5);
        $this->assertSame(1199, $t['discount']);
        $this->assertSame(539, $t['pix_discount']);
        $this->assertSame(11990 - 1199 - 539 + 1890, $t['total']);
    }

    public function testFixedCouponNeverExceedsSubtotal(): void
    {
        $t = Totals::compute([['unit_price_cents' => 1000, 'quantity' => 1]], ['type' => 'fixed', 'value' => 5000], 1500, false, 0);
        $this->assertSame(1000, $t['discount']);
        $this->assertSame(1500, $t['total']);
    }

    public function testFreeShippingCoupon(): void
    {
        $t = Totals::compute($this->lines, ['type' => 'free_shipping', 'value' => 0], 3490, false, 0);
        $this->assertSame(0, $t['shipping']);
        $this->assertTrue($t['free_shipping']);
        $this->assertSame(11990, $t['total']);
    }

    public function testRejectsNegativeInputs(): void
    {
        $t = Totals::compute([['unit_price_cents' => -100, 'quantity' => 3]], ['type' => 'percent', 'value' => 150], -50, true, 80);
        $this->assertSame(0, $t['subtotal']);
        $this->assertSame(0, $t['total']);
    }

    public function testInstallments(): void
    {
        $this->assertSame(1000, Totals::installment(12000, 12));
        $this->assertSame(3334, Totals::installment(10000, 3));
        $this->assertSame(12, Totals::maxInstallments(60000, 12));
        $this->assertSame(4, Totals::maxInstallments(2000, 12));
        $this->assertSame(1, Totals::maxInstallments(300, 12));
    }
}
