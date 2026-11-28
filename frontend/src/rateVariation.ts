import type { ExchangeRate, ExchangeRateHistoryPoint } from './api';

export type RateVariation = {
  direction: 'up' | 'down' | 'flat' | 'unknown';
  absolute: string | null;
  percent: string | null;
  currentRate: string | null;
  previousRate: string | null;
};

const UNKNOWN: RateVariation = {
  direction: 'unknown',
  absolute: null,
  percent: null,
  currentRate: null,
  previousRate: null,
};

const parseRate = (value: unknown): number | null => {
  const rate = typeof value === 'number' ? value : Number(value);
  return Number.isFinite(rate) && rate > 0 ? rate : null;
};

/**
 * Variacion entre las dos ultimas tasas DISTINTAS de una serie.
 *
 * La fuente oficial se consulta cada minuto y el backend guarda una fila nueva
 * aunque el valor no cambie. Comparar contra esa copia daba siempre `flat`;
 * por eso se ignoran las lecturas repetidas del mismo valor.
 *
 * @param points Historial devuelto por la API (mas antiguo primero).
 * @param source Opcionalmente limita la serie a una fuente (`admin_override`
 *               o cualquier oficial).
 */
export function variationFromHistory(points: ExchangeRateHistoryPoint[], source?: string | null): RateVariation {
  const rows = points
    .filter((point) => {
      if (!source) return true;
      const isAdmin = point.source === 'admin_override';
      return source === 'admin_override' ? isAdmin : !isAdmin;
    })
    .map((point, index) => ({
      index,
      rate: parseRate(point.rate),
      day: String(point.effective_date ?? ''),
      validUntil: point.valid_until || '9999-12-31 23:59:59',
    }))
    .filter((row): row is { index: number; rate: number; day: string; validUntil: string } => row.rate !== null);

  if (rows.length === 0) return UNKNOWN;
  rows.sort((left, right) => {
    const byDay = left.day.localeCompare(right.day);
    if (byDay !== 0) return byDay;
    const byValidity = left.validUntil.localeCompare(right.validUntil);
    return byValidity !== 0 ? byValidity : left.index - right.index;
  });

  const current = rows[rows.length - 1];
  let previous: typeof current | null = null;
  for (let index = rows.length - 2; index >= 0; index -= 1) {
    if (Math.abs(rows[index].rate - current.rate) > 1e-10) {
      previous = rows[index];
      break;
    }
  }
  if (previous === null) return UNKNOWN;

  const absolute = current.rate - previous.rate;
  const percent = (absolute / previous.rate) * 100;
  const direction = Math.abs(absolute) < 1e-10 ? 'flat' : absolute > 0 ? 'up' : 'down';
  return {
    direction,
    absolute: absolute.toFixed(10),
    percent: percent.toFixed(10),
    currentRate: String(current.rate),
    previousRate: String(previous.rate),
  };
}

/** Convierte los campos de variacion que ya devuelve la API. */
export function variationFromApi(rate: Pick<ExchangeRate, 'variation_direction' | 'variation_absolute' | 'variation_percent' | 'rate' | 'previous_rate'>): RateVariation {
  const direction = rate.variation_direction ?? 'unknown';
  if (direction === 'unknown' || rate.variation_absolute === null || rate.variation_absolute === undefined) {
    return UNKNOWN;
  }
  return {
    direction,
    absolute: String(rate.variation_absolute),
    percent: rate.variation_percent === null || rate.variation_percent === undefined ? null : String(rate.variation_percent),
    currentRate: rate.rate,
    previousRate: rate.previous_rate ?? null,
  };
}

const localized = (value: string, locale: string, fractionDigits: number): string => {
  const number = Number(value);
  const safe = Object.is(number, -0) ? 0 : number;
  return safe.toLocaleString(locale, { minimumFractionDigits: fractionDigits, maximumFractionDigits: fractionDigits });
};

/** Texto del badge: `+0,049700 (+0,48%)`; `0,00 (0,00%)` si no hay cambio. */
export function variationText(variation: RateVariation, locale: string, noVariationText: string): string {
  if (variation.direction === 'unknown' || variation.absolute === null) return noVariationText;
  const sign = variation.direction === 'up' ? '+' : '';
  const absolute = localized(variation.absolute, locale, 6);
  if (variation.percent === null) return `${sign}${absolute}`;
  return `${sign}${absolute} (${sign}${localized(variation.percent, locale, 2)}%)`;
}

/** Porcentaje que muestra la cabecera del grafico historico. */
export function variationPercentText(variation: RateVariation, locale: string): string {
  if (variation.percent === null) return '';
  const sign = variation.direction === 'up' ? '+' : '';
  return `${sign}${localized(variation.percent, locale, 2)}%`;
}

export function variationArrow(direction: RateVariation['direction']): string {
  if (direction === 'up') return '↑';
  if (direction === 'down') return '↓';
  if (direction === 'flat') return '→';
  return '•';
}
