import { useEffect, useId, useState } from 'react';
import { THEME_EVENT, normalizeTheme, themeById } from '../theme';
import {
  BRAND_COLORS,
  LOGO_ACCESSIBLE_NAME,
  LOGO_ASSETS,
  LOGO_LAYOUT,
  LogoContext,
  LogoSize,
  LogoTheme,
  LogoVariant,
  resolveLogo,
} from './logoAssets';

const currentMode = (): 'light' | 'dark' => {
  const applied = typeof document !== 'undefined' ? document.documentElement.dataset.theme : undefined;
  return themeById(normalizeTheme(applied) ?? 'light').mode;
};

/** Modo claro/oscuro del documento, sin obligar a cada vista a pasar el tema. */
function useThemeMode(): 'light' | 'dark' {
  const [mode, setMode] = useState<'light' | 'dark'>(currentMode);
  useEffect(() => {
    const sync = () => setMode(currentMode());
    window.addEventListener(THEME_EVENT, sync);
    return () => window.removeEventListener(THEME_EVENT, sync);
  }, []);
  return mode;
}

export type LogoProps = {
  /** `full` = horizontal con lema, `compact` = horizontal sin lema, `symbol` = isotipo. */
  variant?: LogoVariant;
  /** `color` en superficies claras, `negative` en oscuras, `mono` para impresión. */
  theme?: LogoTheme | 'auto';
  size?: LogoSize | number;
  showTagline?: boolean;
  context?: LogoContext;
  /** En móvil estrecho sustituye por el símbolo en vez de comprimir wordmark/lema. */
  responsive?: boolean;
  /** Marca redundante (avatar, estados, decoración): no expone nombre accesible. */
  decorative?: boolean;
  className?: string;
  title?: string;
};

type RenderOptions = {
  variant: LogoVariant;
  theme: LogoTheme;
  height: number;
  showTagline: boolean;
  decorative: boolean;
  className?: string;
  slot: string;
};

/**
 * Único punto de renderizado de la marca. Genera SVG vectorial en línea para
 * que las rutas del isotipo y el wordmark outlined no dependan de fuentes
 * externas ni de imágenes rasterizadas.
 */
export function Logo({
  variant,
  theme = 'auto',
  size,
  showTagline,
  context = 'default',
  responsive = false,
  decorative = false,
  className,
  title,
}: LogoProps): JSX.Element {
  const mode = useThemeMode();
  const resolvedTheme: LogoTheme = theme === 'auto' ? (mode === 'dark' ? 'negative' : 'color') : theme;
  const config = resolveLogo({ variant, theme: resolvedTheme, size, showTagline, context });
  const uid = useId().replace(/[^a-zA-Z0-9]/g, '');

  const render = (options: RenderOptions): JSX.Element => {
    const layout = LOGO_LAYOUT[options.variant];
    const showWordmark = options.variant !== 'symbol';
    const showFullTagline = showWordmark && options.showTagline && Boolean(layout.tagline);
    const gradient = (name: string) => `${name}-sederg-logo-${uid}-${options.slot}`;
    const ink = options.theme === 'negative'
      ? BRAND_COLORS.white
      : options.theme === 'mono'
        ? BRAND_COLORS.navy
        : undefined;
    const primaryInk = ink ?? BRAND_COLORS.navy;
    const accentInk = ink ?? BRAND_COLORS.red;
    const taglineInk = ink ?? BRAND_COLORS.gray;
    const symbolScale = layout.symbol.size / LOGO_ASSETS.isotipo.viewBox[3];
    const accessibleName = title ?? LOGO_ACCESSIBLE_NAME;

    const wordmarkGroup = (key: 'sederg' | 'pay', fill: string, x: number) => {
      const font = LOGO_ASSETS.wordmark[key];
      const weight = layout.wordmark.size / font.upem;
      return (
        <g transform={`translate(${x} ${layout.wordmark.y}) scale(${weight} ${-weight})`} fill={fill}>
          <path d={font.d} />
        </g>
      );
    };

    const payX = layout.wordmark.x
      + LOGO_ASSETS.wordmark.sederg.width * (layout.wordmark.size / LOGO_ASSETS.wordmark.sederg.upem)
      + layout.wordmark.size * 0.1;
    const taglineFont = LOGO_ASSETS.tagline;
    const taglineScale = layout.tagline ? layout.tagline.size / taglineFont.upem : 0;

    return (
      <svg
        className={['brand-logo', `brand-logo--${options.variant}`, `brand-logo--${options.theme}`, options.className].filter(Boolean).join(' ')}
        viewBox={`0 0 ${layout.width} ${layout.height}`}
        width={options.height * (layout.width / layout.height)}
        height={options.height}
        role={options.decorative ? undefined : 'img'}
        aria-hidden={options.decorative ? true : undefined}
        aria-label={options.decorative ? undefined : accessibleName}
        focusable="false"
        style={{ display: 'block', flexShrink: 0, maxWidth: '100%' }}
      >
        {!options.decorative && <title>{accessibleName}</title>}
        {options.theme === 'color' && (
          <defs>
            {Object.entries(LOGO_ASSETS.isotipo.gradients).map(([name, stops]) => (
              <linearGradient key={name} id={gradient(name)} x1="0" y1="0" x2="1" y2="1">
                {stops.map((stop) => <stop key={stop.offset} offset={stop.offset} stopColor={stop.color} />)}
              </linearGradient>
            ))}
          </defs>
        )}
        <g transform={`translate(${layout.symbol.x} ${layout.symbol.y}) scale(${symbolScale})`}>
          {LOGO_ASSETS.isotipo.paths.map((path) => (
            <path key={path.fill} d={path.d} fill={ink ?? `url(#${gradient(path.fill)})`} />
          ))}
        </g>
        {showWordmark && (
          <>
            {wordmarkGroup('sederg', primaryInk, layout.wordmark.x)}
            {wordmarkGroup('pay', accentInk, payX)}
          </>
        )}
        {showFullTagline && layout.tagline && (
          <g transform={`translate(${layout.tagline.x} ${layout.tagline.y}) scale(${taglineScale} ${-taglineScale})`} fill={taglineInk}>
            <path d={taglineFont.d} />
          </g>
        )}
      </svg>
    );
  };

  if (!responsive) {
    return render({ ...config, decorative, className, slot: 'single' });
  }

  return (
    <span className="brand-logo-responsive">
      <span className="brand-logo-responsive-wide">
        {render({ ...config, decorative, slot: 'wide' })}
      </span>
      <span className="brand-logo-responsive-small">
        {render({
          variant: 'symbol',
          theme: config.theme,
          height: Math.min(config.height, 40),
          showTagline: false,
          decorative,
          slot: 'small',
        })}
      </span>
    </span>
  );
}

export default Logo;
