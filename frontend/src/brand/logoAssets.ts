/**
 * SEDERG_PAY — mapa único del sistema de logos.
 *
 * Todas las variantes se construyen con las mismas rutas vectoriales del
 * isotipo aprobado en Stage 4 y el wordmark Montserrat / lema Inter. El
 * componente `Logo` es el único consumidor de este módulo: ninguna vista
 * debe escribir rutas de assets ni colores de marca por su cuenta.
 */
import paths from './brand-paths.json';

export type LogoVariant = 'full' | 'compact' | 'symbol';
export type LogoTheme = 'color' | 'negative' | 'mono';
export type LogoContext =
  | 'landing'
  | 'institutional'
  | 'header'
  | 'navbar'
  | 'sidebar'
  | 'auth'
  | 'dashboard'
  | 'footer'
  | 'avatar'
  | 'app'
  | 'loading'
  | 'error'
  | 'mobile'
  | 'print'
  | 'default';
export type LogoSize = 'xs' | 'sm' | 'md' | 'lg' | 'xl' | 'display';
export type ResolvedLogo = {
  variant: LogoVariant;
  theme: LogoTheme;
  size: LogoSize | number;
  showTagline: boolean;
  height: number;
};

export const BRAND_COLORS = {
  navy: '#102A56',
  blue: '#2569D8',
  red: '#D93645',
  white: '#FFFFFF',
  gray: '#667085',
  soft: '#EFF4FA',
} as const;

export const LOGO_ASSETS = paths;

type Layout = {
  width: number;
  height: number;
  symbol: { x: number; y: number; size: number };
  wordmark: { x: number; y: number; size: number; firstName: string; secondName: string };
  tagline?: { x: number; y: number; size: number };
};

/** Composiciones derivadas del tablero Stage 4; unidades del viewBox del SVG. */
export const LOGO_LAYOUT: Record<LogoVariant, Layout> = {
  full: {
    width: 372,
    height: 96,
    symbol: { x: 8, y: 17, size: 62 },
    wordmark: { x: 100, y: 52, size: 38, firstName: 'sederg', secondName: 'pay' },
    tagline: { x: 100, y: 78, size: 14 },
  },
  compact: {
    width: 330,
    height: 72,
    symbol: { x: 8, y: 10, size: 52 },
    wordmark: { x: 85, y: 48, size: 34, firstName: 'sederg', secondName: 'pay' },
  },
  symbol: {
    width: LOGO_ASSETS.isotipo.viewBox[2],
    height: LOGO_ASSETS.isotipo.viewBox[3],
    symbol: { x: 0, y: 0, size: LOGO_ASSETS.isotipo.viewBox[3] },
    wordmark: { x: 0, y: 0, size: 0, firstName: 'sederg', secondName: 'pay' },
  },
};

export const SIZE_HEIGHT: Record<LogoSize, number> = {
  xs: 18,
  sm: 22,
  md: 30,
  lg: 38,
  xl: 52,
  display: 76,
};

const CONTEXT_RULES: Record<LogoContext, { variant: LogoVariant; size: LogoSize; showTagline: boolean }> = {
  landing: { variant: 'full', size: 'display', showTagline: true },
  institutional: { variant: 'full', size: 'xl', showTagline: true },
  header: { variant: 'compact', size: 'md', showTagline: false },
  navbar: { variant: 'compact', size: 'md', showTagline: false },
  sidebar: { variant: 'symbol', size: 'sm', showTagline: false },
  auth: { variant: 'compact', size: 'lg', showTagline: false },
  dashboard: { variant: 'compact', size: 'md', showTagline: false },
  footer: { variant: 'compact', size: 'sm', showTagline: false },
  avatar: { variant: 'symbol', size: 'xs', showTagline: false },
  app: { variant: 'symbol', size: 'sm', showTagline: false },
  loading: { variant: 'symbol', size: 'xs', showTagline: false },
  error: { variant: 'symbol', size: 'xs', showTagline: false },
  mobile: { variant: 'symbol', size: 'sm', showTagline: false },
  print: { variant: 'compact', size: 'lg', showTagline: false },
  default: { variant: 'compact', size: 'md', showTagline: false },
};

/**
 * Resuelve variante, tema y tamaño. El contexto decide la composición por
 * defecto; las props explícitas ganan, excepto en `symbol`, que nunca muestra
 * wordmark ni lema (en tamaños reducidos se elimina, nunca se comprime).
 */
export function resolveLogo(options: {
  variant?: LogoVariant;
  theme?: LogoTheme;
  size?: LogoSize | number;
  showTagline?: boolean;
  context?: LogoContext;
}): ResolvedLogo {
  const rule = CONTEXT_RULES[options.context ?? 'default'];
  const variant: LogoVariant = options.variant ?? rule.variant;
  const size = options.size ?? rule.size;
  const showTagline = variant === 'full' && (options.showTagline ?? (options.variant === 'full' ? true : rule.showTagline));
  return {
    variant,
    theme: options.theme ?? 'color',
    size,
    showTagline,
    height: typeof size === 'number' ? size : SIZE_HEIGHT[size],
  };
}

export const LOGO_ACCESSIBLE_NAME = 'SEDERG PAY — Tu remesa, más cerca.';
