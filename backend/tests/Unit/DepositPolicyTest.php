<?php

declare(strict_types=1);

namespace tests\Unit;

use app\Domain\Accounting\DepositPolicy;
use DomainException;
use PHPUnit\Framework\TestCase;

final class DepositPolicyTest extends TestCase
{
    public function testDepositIncreasesTheSelectedCashAccountAgainstCapital(): void
    {
        self::assertSame([
            ['account_code' => 'accounting-cash-rub', 'direction' => 'debit', 'amount' => '1500.00', 'currency' => 'RUB'],
            ['account_code' => 'accounting-capital-rub', 'direction' => 'credit', 'amount' => '1500.00', 'currency' => 'RUB'],
        ], (new DepositPolicy())->entries('accounting-cash-rub', '1500'));
    }

    public function testDepositIntoCommissionAccountKeepsItsCurrency(): void
    {
        self::assertSame([
            ['account_code' => 'accounting-commission-cup', 'direction' => 'debit', 'amount' => '25.50', 'currency' => 'CUP'],
            ['account_code' => 'accounting-capital-cup', 'direction' => 'credit', 'amount' => '25.50', 'currency' => 'CUP'],
        ], (new DepositPolicy())->entries('accounting-commission-cup', '25.50'));
    }

    public function testInternalAccountsCannotReceiveDeposits(): void
    {
        $this->expectException(DomainException::class);
        (new DepositPolicy())->entries('accounting-clearing-rub', '10.00');
    }

    public function testZeroAmountIsRejected(): void
    {
        $this->expectException(DomainException::class);
        (new DepositPolicy())->entries('accounting-cash-rub', '0');
    }

    public function testAmountsWithMoreThanTwoDecimalsAreRejected(): void
    {
        $this->expectException(DomainException::class);
        (new DepositPolicy())->entries('accounting-cash-rub', '10.005');
    }
}
