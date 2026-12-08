<?php

declare(strict_types=1);

namespace tests\Unit;

use app\Domain\Remittance\RemittanceStateMachine;
use DomainException;
use PHPUnit\Framework\TestCase;

final class RemittanceStateMachineTest extends TestCase
{
    public function testAllowsComplianceReviewAfterPaymentRequest(): void
    {
        (new RemittanceStateMachine())->assertCanTransition(
            'awaiting_payment',
            'compliance_review'
        );

        self::assertTrue(true);
    }

    public function testRejectsDirectCompletion(): void
    {
        $this->expectException(DomainException::class);

        (new RemittanceStateMachine())->assertCanTransition(
            'awaiting_payment',
            'completed'
        );
    }

    public function testAllowsCashDeliveryConfirmationFlow(): void
    {
        $sm = new RemittanceStateMachine();
        $sm->assertCanTransition('approved', 'funds_confirmed');
        $sm->assertCanTransition('funds_confirmed', 'payout_pending');
        $sm->assertCanTransition('payout_pending', 'paid');
        $sm->assertCanTransition('paid', 'reconciliation_pending');
        $sm->assertCanTransition('reconciliation_pending', 'completed');

        self::assertTrue(true);
    }

    public function testLiquidityReviewCanBeApprovedOrRejectedBeforePayment(): void
    {
        $sm = new RemittanceStateMachine();
        $sm->assertCanTransition('liquidity_review', 'awaiting_payment');
        $sm->assertCanTransition('liquidity_review', 'rejected');

        self::assertTrue(true);
    }

    public function testLiquidityReviewCannotJumpDirectlyToCompliance(): void
    {
        $this->expectException(DomainException::class);
        (new RemittanceStateMachine())->assertCanTransition('liquidity_review', 'compliance_review');
    }
}
