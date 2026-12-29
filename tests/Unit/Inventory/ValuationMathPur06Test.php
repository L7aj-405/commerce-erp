<?php

namespace Tests\Unit\Inventory;

use App\Services\Inventory\Valuation\ValuationMath;
use PHPUnit\Framework\TestCase;

/** PUR-06 (P6-6): half-up rounding at scale 4, one rounding per operation, exchange rates with 8 decimals. */
class ValuationMathPur06Test extends TestCase
{
    public function test_rounding_is_half_up_away_from_zero_at_four_decimals(): void
    {
        $this->assertSame('1.0001', ValuationMath::round4('1.00005'));
        $this->assertSame('1.0000', ValuationMath::round4('1.00004999'));
        $this->assertSame('-1.0001', ValuationMath::round4('-1.00005'));
        $this->assertSame('-1.0000', ValuationMath::round4('-1.00004999'));
        $this->assertSame('0.0000', ValuationMath::round4('-0.00004'), 'No negative zero.');
        $this->assertSame('12.0000', ValuationMath::round4('12'));
        $this->assertSame('0.0001', ValuationMath::mul('0.0001', '0.5'));
    }

    public function test_quotients_are_rounded_once(): void
    {
        $this->assertSame('33.3333', ValuationMath::mulDiv('100', '1', '3'));
        $this->assertSame('66.6667', ValuationMath::mulDiv('200', '1', '3'));
        $this->assertSame('100.0000', ValuationMath::mulDiv('100', '3', '3'));
        $this->assertSame('10.0000', ValuationMath::mulDiv('40.0001', '1', '4'));
        $this->assertSame('103.3333', ValuationMath::div('1550', '15'));
        $this->assertSame('0.6667', ValuationMath::div('2', '3'));
    }

    public function test_discounted_net_unit_price(): void
    {
        $this->assertSame('90.0000', ValuationMath::discounted('100.0000', '10.0000'));
        $this->assertSame('8.7499', ValuationMath::discounted('9.9999', '12.5'));
        $this->assertSame('100.0000', ValuationMath::discounted('100', null));
        $this->assertSame('100.0000', ValuationMath::discounted('100', ''));
        $this->assertSame('0.0000', ValuationMath::discounted('100', '100'));
    }

    public function test_negative_values(): void
    {
        $this->assertSame('-16.6667', ValuationMath::mulDiv('-50', '1', '3'));
        $this->assertSame('-25.0000', ValuationMath::mul('5', '-5'));
        $this->assertSame('-5.0000', ValuationMath::neg('5'));
        $this->assertSame('0.0000', ValuationMath::neg('0'));
        $this->assertSame('3.5000', ValuationMath::abs('-3.5'));
        $this->assertSame('-2.0000', ValuationMath::min('-2', '1'));
        $this->assertSame('-1.0000', ValuationMath::add('1.0000', '-2.0000'));
        $this->assertSame('3.0000', ValuationMath::sub('1.0000', '-2.0000'));
        $this->assertTrue(ValuationMath::isPositive('0.0001'));
        $this->assertFalse(ValuationMath::isPositive('-0.0001'));
        $this->assertTrue(ValuationMath::isZero('0.0000'));
    }

    public function test_exchange_rates_with_eight_decimals_are_accepted(): void
    {
        $this->assertSame('101.2346', ValuationMath::mul('10', '10.12345678'));
        $this->assertSame('134.2775', ValuationMath::mul('12.3456', '10.87654321'));
        $this->assertSame(0, ValuationMath::cmp('10.00000000', '10'));
        $this->assertSame(1, ValuationMath::cmp('10.00000001', '10'));
    }
}
