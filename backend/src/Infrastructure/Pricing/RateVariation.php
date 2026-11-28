<?php

declare(strict_types=1);

namespace app\Infrastructure\Pricing;

/**
 * Calculo de la variacion entre dos tasas de cambio.
 *
 * Se aísla de la consulta a la base de datos para que la definicion de
 * "variacion" sea unica y comprobable: se compara la tasa vigente con la
 * ultima tasa anterior que tenga un valor DISTINTO. Las lecturas repetidas
 * por el refresco periodico de la fuente oficial no cuentan como variacion.
 */
final class RateVariation
{
    /**
     * @return array{direction: string, absolute: string|null, percent: string|null}
     */
    public static function calculate(string $currentRate, ?string $previousRate): array
    {
        if ($previousRate === null) {
            return ['direction' => 'unknown', 'absolute' => null, 'percent' => null];
        }

        $absolute = bcsub($currentRate, $previousRate, 10);
        $comparison = bccomp($absolute, '0', 10);
        $direction = $comparison === 0 ? 'flat' : ($comparison > 0 ? 'up' : 'down');
        $percent = bccomp($previousRate, '0', 10) !== 0
            ? bcmul(bcdiv($absolute, $previousRate, 12), '100', 10)
            : null;

        return ['direction' => $direction, 'absolute' => $absolute, 'percent' => $percent];
    }
}
