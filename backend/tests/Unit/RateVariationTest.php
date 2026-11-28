<?php

declare(strict_types=1);

namespace tests\Unit;

use app\Infrastructure\Pricing\RateVariation;
use PHPUnit\Framework\TestCase;

final class RateVariationTest extends TestCase
{
    public function testDetectsIncreaseAgainstPreviousDistinctRate(): void
    {
        $variation = RateVariation::calculate('10.4260800000', '10.3763800000');

        self::assertSame('up', $variation['direction']);
        self::assertSame('0.0497000000', $variation['absolute']);
        self::assertSame('0.4789724354', $variation['percent']);
    }

    public function testDetectsDecreaseAgainstPreviousDistinctRate(): void
    {
        $variation = RateVariation::calculate('0.2930000000', '0.2936700000');

        self::assertSame('down', $variation['direction']);
        self::assertSame('-0.0006700000', $variation['absolute']);
        self::assertSame('-0.2281472400', $variation['percent']);
    }

    public function testFlatWhenBothRatesAreEqual(): void
    {
        $variation = RateVariation::calculate('10.4260800000', '10.4260800000');

        self::assertSame('flat', $variation['direction']);
        self::assertSame('0.0000000000', $variation['absolute']);
        self::assertSame('0.0000000000', $variation['percent']);
    }

    public function testUnknownWhenThereIsNoPreviousRate(): void
    {
        $variation = RateVariation::calculate('10.4260800000', null);

        self::assertSame('unknown', $variation['direction']);
        self::assertNull($variation['absolute']);
        self::assertNull($variation['percent']);
    }

    public function testPercentIsOmittedWhenPreviousRateIsZero(): void
    {
        $variation = RateVariation::calculate('10.4260800000', '0.0000000000');

        self::assertSame('up', $variation['direction']);
        self::assertSame('10.4260800000', $variation['absolute']);
        self::assertNull($variation['percent']);
    }
}
