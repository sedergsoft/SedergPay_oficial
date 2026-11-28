# SEDERG_PAY — Guía breve del sistema de logos

La identidad aprobada en Stage 4 se mantiene sin cambios: símbolo de flujo/ribbon azul‑rojo,
wordmark **SEDERG PAY** (PAY en rojo) y lema **“Tu remesa, más cerca.”**.
Todo el sistema se implementa en `frontend/src/brand/Logo.tsx` con el mapa único
`frontend/src/brand/logoAssets.ts` y las rutas compartidas en `brand-paths.json`.
Ninguna vista debe escribir rutas de logo ni colores de marca directamente.

## Matriz de uso

| Superficie / fondo | Tema del documento | Variante del componente | Contexto sugerido | Alto recomendado |
| --- | --- | --- | --- | --- |
| Superficie clara, blanca o gris suave (`#EFF4FA`) | claro | color (navy + rojo) | `landing`, `institutional`, `header`, `dashboard`, `footer` | 22–76 px |
| Fondo navy (`#102A56`), azul (`#2569D8`) o fotografía oscura | oscuro | negativa (blanco) | cualquier contexto con `theme="negative"` o `theme="auto"` | 22–52 px |
| Sidebar compacta, avatar, app/PWA, espacios < 40 px | claro u oscuro | símbolo solo | `sidebar`, `avatar`, `app`, `mobile` | 18–24 px |
| Impresión, fax, documentos o restricción de color | cualquiera | mono (navy) | `print` con `theme="mono"` | 38 px o más |
| Landing, páginas institucionales, pantallas amplias | claro / oscuro | horizontal **con lema** | `landing`, `institutional` | 52–76 px |
| Cabeceras, navbar, panel, footer | claro / oscuro | horizontal **sin lema** | `header`, `navbar`, `dashboard`, `footer` | 22–34 px |
| Estados de carga, error, avisos | claro / oscuro | símbolo decorativo | `loading`, `error` + `decorative` | 18 px |
| Favicon, manifest, Apple touch, Safari | — | símbolo solo (nunca el logo completo) | assets generados | 16–512 px |
| Social preview / Open Graph sobre fondo navy | oscuro | horizontal negativo sin lema | `social-preview.svg` + PNG derivado | 64 px |
| Correos transaccionales sobre fondo claro | claro | horizontal con color (navy + rojo) | `logo-email.png`, servido por URL HTTPS | 72 px |
| Cabeceras de correo sobre navy/azul | oscuro | horizontal negativo (blanco) | `logo-email-inverted.png`, servido por URL HTTPS | 72 px |

`showTagline` solo tiene efecto en la variante `full`. En tamaños reducidos el
wordmark y el lema **se eliminan**, nunca se comprimen. El componente calcula
ancho y alto desde el `viewBox`, por lo que no hay saltos de layout al cargar.

## Accesibilidad

- Marca informativa: `<Logo context="landing" />` expone `role="img"` y el nombre
  accesible `SEDERG PAY — Tu remesa, más cerca.` (traducible mediante `title`).
- Marca decorativa o redundante (sidebar con texto “Plataforma”, estados de
  carga/error, avatares): `<Logo context="loading" decorative />` añade
  `aria-hidden="true"` y no expone nombre accesible.
- El texto del lema en el footer es contenido real (`brand.slogan`), por lo que
  el logo del footer se usa sin lema para no duplicar información.

## Prohibido

- Estirar, deformar, rotar, recortar, escalar de forma no proporcional.
- Recolorear libremente, aplicar degradados nuevos, sombras, brillos, bordes o
  `filter` CSS. Las variantes son solo `color`, `negative` y `mono`.
- Sustituir el SVG por PNG/JPG en la interfaz. Los PNG existen únicamente donde
  el formato lo exige (favicon raster, Apple touch icon, iconos PWA).
- Usar el logo completo en favicon o iconos de app: siempre el símbolo solo.
- Reducir por debajo de 18 px de alto en símbolo o 22 px en horizontal.
- Pegar el logo directamente sobre fotografía clara o fondos de bajo contraste
  sin la variante negativa o un tile opaco.

## Tokens

| Token | Valor | Uso |
| --- | --- | --- |
| `--brand-navy` | `#102A56` | Wordmark, mono, fondo de tiles |
| `--brand-blue` | `#2569D8` | Azul de marca en UI |
| `--brand-red` | `#D93645` | PAY y acentos |
| `--brand-white` | `#FFFFFF` | Variante negativa |
| `--brand-gray` | `#667085` | Lema |
| `--brand-soft` | `#EFF4FA` | Fondo suave / tile Apple |

Tipografía: **Montserrat** para el wordmark (contorneado en el SVG) e **Inter**
para la interfaz y el lema. Se carga Montserrat junto a la estrategia
tipográfica existente en `index.html`, sin duplicar estilos.

## Regeneración de assets

```bash
python frontend/scripts/generate_brand_paths.py   # isotipo desde sedergpay.png + maestros SVG
python frontend/scripts/generate_pwa_icons.py     # favicon, PWA, social preview y logos de correo
```

El isotipo se traza desde
`identidad visual/SEDERG_PAY_Master_Contornos_Corregidos/sedergpay.png` (o desde
la copia embebida en `_raster_embedded_backup/isotipo_master-raster.svg`). El
trazo separa azul y rojo, los convierte a contornos Bézier con `potrace` y
normaliza al viewBox `145x120` sin deformar la proporción. El generador también
reescribe los cinco SVG maestros de esa carpeta. Requiere `numpy`, `Pillow` y
`potrace`.

Los PNG de correo se publican en `frontend/public/assets/sederg-pay/` y se
referencian desde `VerificationMailer` mediante URL absoluta (variables
`SEDERG_EMAIL_LOGO_URL` y `SEDERG_EMAIL_LOGO_INVERTED_URL`, o derivadas de
`SEDERG_APP_URL`). **Nunca se incrustan como `data:` URI**: Gmail, Outlook y
Apple Mail las bloquean y los proveedores como Brevo las eliminan al sanitizar
el HTML. Tampoco se usa `cid:` sin adjuntar la pieza `multipart/related`, que
era el caso anterior y dejaba la imagen rota.

## Pendiente de aprobación de diseño

- El isotipo se genera desde el PNG aprobado `sedergpay.png`, no desde una
  reconstrucción manual. El README de la carpeta maestro recomienda revisión
  vectorial manual antes de usarlo como master definitivo de marca registrada.
- El wordmark y el lema se generan con Montserrat/Inter siguiendo los maestros
  vectoriales de `SEDERG_PAY_Logo_SVG_y_Prompt`, cuya guía también pide verificar
  el lettering frente al tablero aprobado. No se han alterado proporciones,
  colores ni significado.
