<?php

declare(strict_types=1);

namespace app\Domain\Accounting;

use app\Domain\Ledger\DoubleEntryValidator;
use DomainException;

/**
 * Regla contable de un depósito en una cuenta de la empresa.
 *
 * El dinero entra desde fuera de la plataforma: se aumenta el activo elegido
 * (debe) y se reconoce la aportación de capital en la misma moneda (haber).
 */
final class DepositPolicy
{
    /** Cuentas en las que se puede depositar dinero (excluye las internas de liquidación/capital). */
    public const DEPOSITABLE_ACCOUNTS = [
        'accounting-cash-rub',
        'accounting-cash-cup',
        'accounting-commission-rub',
        'accounting-commission-cup',
    ];

    public function __construct(private readonly DoubleEntryValidator $validator = new DoubleEntryValidator())
    {
    }

    /**
     * @return list<array{account_code:string,direction:string,amount:string,currency:string}>
     */
    public function entries(string $accountCode, string $amount): array
    {
        if (!in_array($accountCode, self::DEPOSITABLE_ACCOUNTS, true)) {
            throw new DomainException('La cuenta seleccionada no admite depósitos');
        }
        $normalized = $this->amount($amount);
        $currency = strtoupper(substr($accountCode, -3));

        $entries = [
            [
                'account_code' => $accountCode,
                'direction' => 'debit',
                'amount' => $normalized,
                'currency' => $currency,
            ],
            [
                'account_code' => 'accounting-capital-' . strtolower($currency),
                'direction' => 'credit',
                'amount' => $normalized,
                'currency' => $currency,
            ],
        ];
        $this->validator->assertBalanced($this->forValidator($entries));

        return $entries;
    }

    /** @param list<array{account_code:string,direction:string,amount:string,currency:string}> $entries */
    private function forValidator(array $entries): array
    {
        return array_map(
            static fn (array $entry): array => [
                'direction' => $entry['direction'],
                'amount' => $entry['amount'],
                'currency' => $entry['currency'],
            ],
            $entries
        );
    }

    private function amount(string $value): string
    {
        if (preg_match('/^\d+(?:\.\d{1,2})?$/', trim($value)) !== 1) {
            throw new DomainException('El importe del depósito debe ser un número positivo con hasta 2 decimales');
        }
        $normalized = bcadd(trim($value), '0.00', 2);
        if (bccomp($normalized, '0', 2) <= 0) {
            throw new DomainException('El importe del depósito debe ser mayor que cero');
        }

        return $normalized;
    }
}
