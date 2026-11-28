<?php

declare(strict_types=1);

namespace app\Domain\Accounting;

use app\Domain\Ledger\DoubleEntryValidator;
use DomainException;

/**
 * Reglas contables puras de una remesa.
 *
 * No depende de Yii ni de la base de datos: convierte los importes guardados
 * en la remesa (snapshot de la cotización) en partidas balanceadas por moneda.
 *
 * Convención de signos, igual que el ledger existente:
 *  - debit aumenta las cuentas de activo (efectivo y comisiones);
 *  - credit aumenta la cuenta de liquidación/conversión (contrapartida).
 *
 * Evento "recepción de dinero": entra el dinero del remitente en la moneda de
 * origen. Evento "entrega de dinero": sale el dinero hacia el beneficiario en
 * la moneda de destino. El tipo de cambio aplicado es el snapshot de la remesa.
 */
final class RemittanceAccountingPolicy
{
    public const CASH_PREFIX = 'accounting-cash-';
    public const COMMISSION_PREFIX = 'accounting-commission-';
    public const CLEARING_PREFIX = 'accounting-clearing-';

    public function __construct(private readonly DoubleEntryValidator $validator = new DoubleEntryValidator())
    {
    }

    /**
     * @param array<string,mixed> $remittance
     * @return list<array{account_code:string,direction:string,amount:string,currency:string}>
     */
    public function fundsReceived(array $remittance): array
    {
        $sendCurrency = $this->currency($remittance, 'send_currency');
        $receiveCurrency = $this->currency($remittance, 'receive_currency');
        $feeCurrency = $this->currency($remittance, 'fee_currency');
        $mode = $this->feeMode($remittance, $sendCurrency, $receiveCurrency, $feeCurrency);

        $send = $this->amount($remittance['send_amount'] ?? null, 'send_amount');
        $fee = $this->amount($remittance['fee_amount'] ?? null, 'fee_amount');
        $totalDebit = $this->amount($remittance['total_debit_amount'] ?? null, 'total_debit_amount');

        $entries = [$this->entry(self::CASH_PREFIX . strtolower($sendCurrency), 'debit', $send, $sendCurrency)];
        $settled = $send;

        if ($mode === 'add_to_send') {
            $this->assertSameCurrency($feeCurrency, $sendCurrency, 'add_to_send');
            if (bccomp($fee, '0', 2) > 0) {
                $entries[] = $this->entry(self::COMMISSION_PREFIX . strtolower($sendCurrency), 'debit', $fee, $sendCurrency);
                $settled = bcadd($send, $fee, 2);
            }
            if (bccomp($settled, $totalDebit, 2) !== 0) {
                throw new DomainException('La remesa no es coherente: total debitado distinto de envío más comisión');
            }
        } else {
            $this->assertSameCurrency($feeCurrency, $receiveCurrency, 'deduct_from_receive');
            if (bccomp($send, $totalDebit, 2) !== 0) {
                throw new DomainException('La remesa no es coherente: total debitado distinto del importe enviado');
            }
        }

        $entries[] = $this->entry(self::CLEARING_PREFIX . strtolower($sendCurrency), 'credit', $settled, $sendCurrency);
        $this->assertBalanced($entries);

        return $entries;
    }

    /**
     * @param array<string,mixed> $remittance
     * @return list<array{account_code:string,direction:string,amount:string,currency:string}>
     */
    public function payoutDelivered(array $remittance): array
    {
        $sendCurrency = $this->currency($remittance, 'send_currency');
        $receiveCurrency = $this->currency($remittance, 'receive_currency');
        $feeCurrency = $this->currency($remittance, 'fee_currency');
        $mode = $this->feeMode($remittance, $sendCurrency, $receiveCurrency, $feeCurrency);

        $receive = $this->amount($remittance['receive_amount'] ?? null, 'receive_amount');
        $fee = $this->amount($remittance['fee_amount'] ?? null, 'fee_amount');

        $entries = [];
        if ($mode === 'add_to_send') {
            // La comisión ya se separó al recibir el dinero; aquí solo sale el pago.
            $entries[] = $this->entry(self::CASH_PREFIX . strtolower($receiveCurrency), 'credit', $receive, $receiveCurrency);
            $entries[] = $this->entry(self::CLEARING_PREFIX . strtolower($receiveCurrency), 'debit', $receive, $receiveCurrency);
        } else {
            // La comisión se deduce del importe a recibir: se retiene en la
            // cuenta de comisiones de la moneda de destino.
            $gross = bcadd($receive, $fee, 2);
            $entries[] = $this->entry(self::CASH_PREFIX . strtolower($receiveCurrency), 'credit', $gross, $receiveCurrency);
            if (bccomp($fee, '0', 2) > 0) {
                $entries[] = $this->entry(self::COMMISSION_PREFIX . strtolower($receiveCurrency), 'debit', $fee, $receiveCurrency);
            }
            $entries[] = $this->entry(self::CLEARING_PREFIX . strtolower($receiveCurrency), 'debit', $receive, $receiveCurrency);
        }

        $this->assertBalanced($entries);

        return $entries;
    }

    /**
     * @param list<array{account_code:string,direction:string,amount:string,currency:string}> $entries
     * @return list<array{account_code:string,direction:string,amount:string,currency:string}>
     */
    public function reverse(array $entries): array
    {
        $reversed = [];
        foreach (array_reverse($entries) as $entry) {
            $reversed[] = [
                'account_code' => $entry['account_code'],
                'direction' => $entry['direction'] === 'debit' ? 'credit' : 'debit',
                'amount' => $entry['amount'],
                'currency' => $entry['currency'],
            ];
        }
        $this->assertBalanced($reversed);

        return $reversed;
    }

    /**
     * @param list<array{account_code:string,direction:string,amount:string,currency:string}> $entries
     */
    private function assertBalanced(array $entries): void
    {
        $forValidator = array_map(
            static fn (array $entry): array => [
                'direction' => $entry['direction'],
                'amount' => $entry['amount'],
                'currency' => $entry['currency'],
            ],
            $entries
        );
        $this->validator->assertBalanced($forValidator);
    }

    /**
     * @param array<string,mixed> $remittance
     */
    private function feeMode(array $remittance, string $sendCurrency, string $receiveCurrency, string $feeCurrency): string
    {
        $metadata = $remittance['metadata'] ?? null;
        if (is_string($metadata) && $metadata !== '') {
            $decoded = json_decode($metadata, true);
            $metadata = is_array($decoded) ? $decoded : [];
        }
        $mode = is_array($metadata) ? ($metadata['fee_mode'] ?? null) : null;

        if (!is_string($mode) || !in_array($mode, ['add_to_send', 'deduct_from_receive'], true)) {
            // Las remesas antiguas no guardaban fee_mode: se infiere de la
            // moneda en que se cobró la comisión.
            if ($feeCurrency === $sendCurrency) {
                return 'add_to_send';
            }
            if ($feeCurrency === $receiveCurrency) {
                return 'deduct_from_receive';
            }
            throw new DomainException('No se puede determinar el modo de comisión de la remesa');
        }

        return $mode;
    }

    /** @param array<string,mixed> $remittance */
    private function currency(array $remittance, string $key): string
    {
        $value = strtoupper(trim((string) ($remittance[$key] ?? '')));
        if (!in_array($value, ['RUB', 'CUP'], true)) {
            throw new DomainException("La contabilidad solo admite las monedas RUB y CUP ({$key})");
        }

        return $value;
    }

    private function assertSameCurrency(string $actual, string $expected, string $mode): void
    {
        if ($actual !== $expected) {
            throw new DomainException("La comisión de {$mode} debe estar en {$expected}");
        }
    }

    private function amount(mixed $value, string $field): string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new DomainException("Importe inválido en {$field}");
        }
        $normalized = bcadd((string) $value, '0.00', 2);
        if (bccomp($normalized, '0', 2) < 0) {
            throw new DomainException("El importe {$field} no puede ser negativo");
        }

        return $normalized;
    }

    private function entry(string $accountCode, string $direction, string $amount, string $currency): array
    {
        return [
            'account_code' => $accountCode,
            'direction' => $direction,
            'amount' => $amount,
            'currency' => $currency,
        ];
    }
}
