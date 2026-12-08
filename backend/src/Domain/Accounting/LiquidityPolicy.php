<?php

declare(strict_types=1);

namespace app\Domain\Accounting;

use DomainException;

/**
 * Regla de liquidez previa a la creación de una remesa.
 *
 * Compara el saldo disponible de la cuenta de la empresa en el país de destino
 * con el importe que debe pagarse al beneficiario. Si el saldo no alcanza, la
 * remesa requiere una decisión manual de los administradores.
 */
final class LiquidityPolicy
{
    public function requiresReview(string $availableBalance, string $payoutAmount): bool
    {
        return bccomp(
            $this->amount($availableBalance, 'available_balance'),
            $this->amount($payoutAmount, 'payout_amount'),
            2
        ) < 0;
    }

    public function shortfall(string $availableBalance, string $payoutAmount): string
    {
        $shortfall = bcsub(
            $this->amount($payoutAmount, 'payout_amount'),
            $this->amount($availableBalance, 'available_balance'),
            2
        );

        return bccomp($shortfall, '0', 2) > 0 ? $shortfall : '0.00';
    }

    private function amount(string $value, string $field): string
    {
        $normalized = trim($value);
        if ($normalized === '' || !is_numeric($normalized)) {
            throw new DomainException("Importe inválido en {$field}");
        }
        $normalized = bcadd($normalized, '0.00', 2);
        if (bccomp($normalized, '0', 2) < 0) {
            throw new DomainException("El importe {$field} no puede ser negativo");
        }

        return $normalized;
    }
}
