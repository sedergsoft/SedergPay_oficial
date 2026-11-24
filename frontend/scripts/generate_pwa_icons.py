"""Genera los assets vectoriales y raster del favicon/PWA de SEDERG_PAY.

Las rutas del símbolo salen de `src/brand/brand-paths.json` (el mismo mapa que
usa el componente `Logo`), por lo que no hay copias divergentes del isotipo.
La rasterización se hace con Chrome headless y el redimensionado con LANCZOS.

Uso: python frontend/scripts/generate_pwa_icons.py
"""

from __future__ import annotations

import json
import re
import shutil
import subprocess
import tempfile
from pathlib import Path

from PIL import Image

ROOT = Path(__file__).resolve().parents[2]
FRONTEND = ROOT / "frontend"
PUBLIC = FRONTEND / "public"
ICONS = PUBLIC / "assets" / "icons"
PATHS = FRONTEND / "src" / "brand" / "brand-paths.json"
CHROME = Path(r"C:\Program Files\Google\Chrome\Application\chrome.exe")
TEMP = Path(tempfile.gettempdir()) / "sederg-brand-icons"
NAVY = "#102A56"
SOFT = "#EFF4FA"


def load() -> dict:
    return json.loads(PATHS.read_text(encoding="utf-8"))


def defs(data: dict) -> str:
    return "<defs>" + "".join(
        f'<linearGradient id="{name}" x1="0" y1="0" x2="1" y2="1">'
        + "".join(f'<stop offset="{s["offset"]}" stop-color="{s["color"]}"/>' for s in stops)
        + "</linearGradient>"
        for name, stops in data["isotipo"]["gradients"].items()
    ) + "</defs>"


def symbol(data: dict, height: float, fill: str | None = None) -> str:
    """Centra el isotipo en un tile de 145 px sin deformar su proporción."""
    paths = data["isotipo"]["paths"]
    body = "".join(
        f'<path d="{p["d"]}" fill="{fill or f"url(#{p["fill"]})"}"/>' for p in paths
    )
    view_width, view_height = data["isotipo"]["viewBox"][2:]
    scale = height / view_height
    width = view_width * scale
    x = (145 - width) / 2
    y = (145 - height) / 2
    return f'<g transform="translate({x:.3f} {y:.3f}) scale({scale:.6f})">{body}</g>'


def svg(data: dict, *, height: float, background: str | None = None, fill: str | None = None) -> str:
    bg = f'<rect width="145" height="145" fill="{background}"/>' if background else ""
    return (
        '<svg xmlns="http://www.w3.org/2000/svg" width="145" height="145" viewBox="0 0 145 145">'
        + defs(data) + bg + symbol(data, height, fill) + "</svg>"
    )


def raster(markup: str, target: Path, size: int = 1024) -> None:
    raster_svg(markup, target, size, size)


def raster_svg(markup: str, target: Path, width: int, height: int) -> None:
    TEMP.mkdir(parents=True, exist_ok=True)
    html = TEMP / "render.html"
    html.write_text(
        '<!doctype html><html><head><style>html,body{margin:0;padding:0;background:transparent}'
        f'svg{{display:block;width:{width}px;height:{height}px}}</style></head><body>{markup}</body></html>',
        encoding="utf-8",
    )
    shot = TEMP / "render.png"
    if shot.exists():
        shot.unlink()
    subprocess.run(
        [
            str(CHROME), "--headless=new", "--disable-gpu", "--no-sandbox",
            "--hide-scrollbars", f"--screenshot={shot}", f"--window-size={width},{height}",
            "--default-background-color=00000000", html.as_uri(),
        ],
        check=True,
        stdout=subprocess.DEVNULL,
        stderr=subprocess.DEVNULL,
    )
    Image.open(shot).convert("RGBA").save(target)


def resize(source: Path, target: Path, size: int) -> None:
    Image.open(source).resize((size, size), Image.Resampling.LANCZOS).save(target)


def lockup(data: dict, *, inverted: bool = False) -> str:
    """Lockup compacto compartido por social preview y correos."""
    sederg = data["wordmark"]["sederg"]
    pay = data["wordmark"]["pay"]
    word_size = 34.0
    scale = word_size / sederg["upem"]
    pay_x = 85 + sederg["width"] * scale + word_size * 0.1
    symbol_scale = 52 / data["isotipo"]["viewBox"][3]
    if inverted:
        defs_markup = ""
        symbol_fill = "#FFFFFF"
        primary = "#FFFFFF"
        accent = "#FFFFFF"
    else:
        defs_markup = defs(data)
        symbol_fill = None
        primary = NAVY
        accent = "#D93645"
    symbol_paths = "".join(
        f'<path d="{p["d"]}" fill="{symbol_fill or f"url(#{p["fill"]})"}"/>'
        for p in data["isotipo"]["paths"]
    )
    return (
        '<svg xmlns="http://www.w3.org/2000/svg" width="330" height="72" viewBox="0 0 330 72" overflow="visible">'
        + defs_markup
        + f'<g transform="translate(8 10) scale({symbol_scale:.6f})">{symbol_paths}</g>'
        + f'<g transform="translate(85 48) scale({scale:.6f} {-scale:.6f})" fill="{primary}">'
        + f'<path d="{sederg["d"]}"/></g>'
        + f'<g transform="translate({pay_x:.3f} 48) scale({scale:.6f} {-scale:.6f})" fill="{accent}">'
        + f'<path d="{pay["d"]}"/></g>'
        + "</svg>"
    )


def negative_lockup(data: dict) -> str:
    """Compact SVG usado en fondos oscuros (social preview)."""
    return lockup(data, inverted=True)


def update_social_preview(data: dict) -> None:
    source = PUBLIC / "assets" / "sederg-pay" / "social-preview.svg"
    markup = source.read_text(encoding="utf-8")
    replacement = (
        '  <g transform="translate(90,110)">\n'
        f"    {negative_lockup(data)}\n"
        "  </g>"
    )
    updated, count = re.subn(
        r'  <g transform="translate\(90,110\)">.*?\n  </g>',
        replacement,
        markup,
        count=1,
        flags=re.S,
    )
    if count != 1:
        raise SystemExit("No se encontró el bloque del logo en social-preview.svg")
    source.write_text(updated, encoding="utf-8")
    raster_svg(updated, source.with_suffix(".png"), 1200, 630)


def main() -> None:
    data = load()
    ICONS.mkdir(parents=True, exist_ok=True)

    # Favicon SVG y máscara Safari: símbolo solo, nunca el logo completo.
    (PUBLIC / "favicon.svg").write_text(svg(data, height=103), encoding="utf-8")
    (ICONS / "safari-pinned-tab.svg").write_text(
        svg(data, height=103, fill=NAVY), encoding="utf-8"
    )

    # Transparente: favicon PNG y tamaños PWA "any".
    transparent = TEMP / "symbol-transparent-1024.png"
    raster(svg(data, height=103), transparent)
    for size in (16, 32, 48, 192, 512):
        resize(transparent, ICONS / f"icon-{size}.png", size)
    resize(transparent, ICONS / "favicon-16.png", 16)
    resize(transparent, ICONS / "favicon-32.png", 32)
    resize(transparent, ICONS / "favicon-48.png", 48)

    # Apple touch: tile claro opaco con padding amplio.
    apple = TEMP / "symbol-apple-1024.png"
    raster(svg(data, height=86, background=SOFT), apple)
    resize(apple, ICONS / "apple-touch-icon-180.png", 180)

    # Maskable: tile navy con símbolo negativo dentro del área segura central.
    maskable = TEMP / "symbol-maskable-1024.png"
    raster(svg(data, height=74, background=NAVY, fill="#FFFFFF"), maskable)
    resize(maskable, ICONS / "icon-maskable-512.png", 512)

    manifest = {
        "name": "SEDERG_PAY — Tu remesa, más cerca.",
        "short_name": "SEDERG_PAY",
        "description": "Remesas entre Rusia y Cuba con tasas transparentes y seguimiento en tiempo real.",
        "lang": "es",
        "start_url": ".",
        "scope": ".",
        "display": "standalone",
        "orientation": "portrait-primary",
        "background_color": SOFT,
        "theme_color": NAVY,
        "icons": [
            {"src": "assets/icons/icon-192.png", "sizes": "192x192", "type": "image/png", "purpose": "any"},
            {"src": "assets/icons/icon-512.png", "sizes": "512x512", "type": "image/png", "purpose": "any"},
            {"src": "assets/icons/icon-maskable-512.png", "sizes": "512x512", "type": "image/png", "purpose": "maskable"},
        ],
    }
    (PUBLIC / "manifest.webmanifest").write_text(
        json.dumps(manifest, ensure_ascii=False, indent=2) + "\n", encoding="utf-8"
    )
    update_social_preview(data)
    generate_email_logos(data)
    print("OK: favicon, manifest, iconos PWA, social preview y logos de correo generados")


def generate_email_logos(data: dict) -> None:
    """Lockups raster para correos: se sirven por HTTPS, nunca como data URI.

    El correo no puede usar SVG en todos los clientes, asi que aqui se genera
    el PNG desde las mismas rutas del componente `Logo`. Las copias del backend
    se mantienen sincronizadas como respaldo del transporte SMTP.
    """
    email_dir = PUBLIC / "assets" / "sederg-pay"
    email_dir.mkdir(parents=True, exist_ok=True)
    targets = [
        ("logo-email.png", False, "sederg-pay-logo.png"),
        ("logo-email-inverted.png", True, "sederg-pay-logo-inverted.png"),
    ]
    for name, inverted, backend_name in targets:
        source = email_dir / name
        raster_svg(lockup(data, inverted=inverted), source, 990, 216)
        for base in (ROOT / "backend" / "resources" / "brand", ROOT / "backend" / "web" / "assets"):
            if base.is_dir():
                shutil.copyfile(source, base / backend_name)


if __name__ == "__main__":
    main()
