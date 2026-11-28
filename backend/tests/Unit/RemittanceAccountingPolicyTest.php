<?php

declare(strict_types=1);

namespace tests\Unit;

use app\Domain\Accounting\RemittanceAccountingPolicy;
use DomainException;
use PHPUnit\Framework\TestCase;

final class RemittanceAccountingPolicyTest extends TestCase
{
    public function testAddToSendSeparatesTheCommissionAtFundsReceipt(): void
    {
        $policy = new RemittanceAccountingPolicy();
        $remittance = $this->remittance([
            'send_amount' => '1000.00',
            'send_currency' => 'RUB',
            'receive_amount' => '9500.00',
            'receive_currency' => 'CUP',
            'fee_amount' => '30.00',
            'fee_currency' => 'RUB',
            'total_debit_amount' => '1030.00',
            'metadata' => ['fee_mode' => 'add_to_send'],
        ]);

        self::assertSame([
            ['account_code' => 'accounting-cash-rub', 'direction' => 'debit', 'amount' => '1000.00', 'currency' => 'RUB'],
            ['account_code' => 'accounting-commission-rub', 'direction' => 'debit', 'amount' => '30.00', 'currency' => 'RUB'],
            ['account_code' => 'accounting-clearing-rub', 'direction' => 'credit', 'amount' => '1030.00', 'currency' => 'RUB'],
        ], $policy->fundsReceived($remittance));

        self::assertSame([
            ['account_code' => 'accounting-cash-cup', 'direction' => 'credit', 'amount' => '9500.00', 'currency' => 'CUP'],
            ['account_code' => 'accounting-clearing-cup', 'direction' => 'debit', 'amount' => '9500.00', 'currency' => 'CUP'],
        ], $policy->payoutDelivered($remittance));
    }

    public function testDeductFromReceiveRetainsTheCommissionAtPayout(): void
    {
        $policy = new RemittanceAccountingPolicy();
        $remittance = $this->remittance([
            'send_amount' => '1000.00',
            'send_currency' => 'RUB',
            'receive_amount' => '9405.00',
            'receive_currency' => 'CUP',
            'fee_amount' => '95.00',
            'fee_currency' => 'CUP',
            'total_debit_amount' => '1000.00',
            'metadata' => ['fee_mode' => 'deduct_from_receive'],
        ]);

        self::assertSame([
            ['account_code' => 'accounting-cash-rub', 'direction' => 'debit', 'amount' => '1000.00', 'currency' => 'RUB'],
            ['account_code' => 'accounting-clearing-rub', 'direction' => 'credit', 'amount' => '1000.00', 'currency' => 'RUB'],
        ], $policy->fundsReceived($remittance));

        self::assertSame([
            ['account_code' => 'accounting-cash-cup', 'direction' => 'credit', 'amount' => '9500.00', 'currency' => 'CUP'],
            ['account_code' => 'accounting-commission-cup', 'direction' => 'debit', 'amount' => '95.00', 'currency' => 'CUP'],
            ['account_code' => 'accounting-clearing-cup', 'direction' => 'debit', 'amount' => '9405.00', 'currency' => 'CUP'],
        ], $policy->payoutDelivered($remittance));
    }

    public function testLegacyRemittanceWithoutFeeModeInfersItFromCurrency(): void
    {
        $policy = new RemittanceAccountingPolicy();
        $remittance = $this->remittance([
            'metadata' => null,
        ]);

        self::assertSame('accounting-commission-rub', $policy->fundsReceived($remittance)[1]['account_code']);
    }

    public function testReversalFlipsEveryDirection(): void
    {
        $policy = new RemittanceAccountingPolicy();
        $remittance = $this->remittance([]);
        $entries = $policy->fundsReceived($remittance);

        self::assertSame([
            ['account_code' => 'accounting-clearing-rub', 'direction' => 'debit', 'amount' => '1030.00', 'currency' => 'RUB'],
            ['account_code' => 'accounting-commission-rub', 'direction' => 'credit', 'amount' => '30.00', 'currency' => 'RUB'],
            ['account_code' => 'accounting-cash-rub', 'direction' => 'credit', 'amount' => '1000.00', 'currency' => 'RUB'],
        ], $policy->reverse($entries));
    }

    public function testRejectsInconsistentTotalDebit(): void
    {
        $policy = new RemittanceAccountingPolicy();
        $remittance = $this->remittance(['total_debit_amount' => '1000.00']);

        $this->expectException(DomainException::class);
        $policy->fundsReceived($remittance);
    }

    /** @param array<string,mixed> $overrides */
    private function remittance(array $overrides): array
    {
        return array_merge([
            'id' => 1,
            'send_amount' => '1000.00',
            'send_currency' => 'RUB',
            'receive_amount' => '9500.00',
            'receive_currency' => 'CUP',
            'exchange_rate' => '9.5000000000',
            'fee_amount' => '30.00',
            'fee_currency' => 'RUB',
            'total_debit_amount' => '1030.00',
            'metadata' => ['fee_mode' => 'add_to_send'],
        ], $overrides);
    }
}
