<?php

declare(strict_types=1);

namespace tests\Unit;

use app\Domain\Accounting\LiquidityPolicy;
use DomainException;
use PHPUnit\Framework\TestCase;

final class LiquidityPolicyTest extends TestCase
{
    public function testDoesNotRequireReviewWhenBalanceCoversPayout(): void
    {
        self::assertFalse((new LiquidityPolicy())->requiresReview('1000.00', '1000.00'));
        self::assertFalse((new LiquidityPolicy())->requiresReview('1500.50', '1000.00'));
    }

    public function testRequiresReviewWhenBalanceIsInsufficient(): void
    {
        self::assertTrue((new LiquidityPolicy())->requiresReview('999.99', '1000.00'));
        self::assertTrue((new LiquidityPolicy())->requiresReview('0', '1000.00'));
    }

    public function testShortfallIsZeroWhenThereIsEnoughBalance(): void
    {
        self::assertSame('0.00', (new LiquidityPolicy())->shortfall('1200', '1000'));
    }

    public function testShortfallReflectsTheMissingAmount(): void
    {
        self::assertSame('250.25', (new LiquidityPolicy())->shortfall('749.75', '1000.00'));
    }

    public function testNegativeAmountsAreRejected(): void
    {
        $this->expectException(DomainException::class);
        (new LiquidityPolicy())->requiresReview('-1.00', '10.00');
    }

    public function testNonNumericAmountsAreRejected(): void
    {
        $this->expectException(DomainException::class);
        (new LiquidityPolicy())->requiresReview('abc', '10.00');
    }
}
