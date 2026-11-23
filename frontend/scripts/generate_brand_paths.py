"""Genera frontend/src/brand/brand-paths.json a partir de las fuentes de marca.

Las rutas del isotipo se copian del master vectorial trazado incluido en
`identidad visual/SEDERG_PAY_Master_Contornos_Corregidos/isotipo_master.svg`.
El wordmark y el lema se convierten a contornos con Montserrat/Inter para que
los SVG funcionen también cuando se cargan como imagen (sin fuentes externas).

Uso: python frontend/scripts/generate_brand_paths.py
Requiere: fonttools, requests (solo para descargar las fuentes la primera vez).
"""

from __future__ import annotations

import json
import re
import sys
from pathlib import Path

from fontTools.pens.svgPathPen import SVGPathPen
from fontTools.pens.transformPen import TransformPen
from fontTools.ttLib import TTFont
from fontTools.varLib.instancer import instantiateVariableFont

ROOT = Path(__file__).resolve().parents[2]
OUT = ROOT / "frontend" / "src" / "brand" / "brand-paths.json"
ISOTIPO = ROOT / "identidad visual" / "SEDERG_PAY_Master_Contornos_Corregidos" / "isotipo_master.svg"
CACHE = ROOT / "frontend" / "scripts" / ".font-cache"

FONTS = {
    "montserrat": "https://raw.githubusercontent.com/google/fonts/main/ofl/montserrat/Montserrat%5Bwght%5D.ttf",
    "inter": "https://raw.githubusercontent.com/google/fonts/main/ofl/inter/Inter%5Bopsz%2Cwght%5D.ttf",
}


def load_font(name: str, weight: int) -> TTFont:
    CACHE.mkdir(parents=True, exist_ok=True)
    target = CACHE / f"{name}-{weight}.ttf"
    if not target.exists():
        import requests

        response = requests.get(FONTS[name], timeout=30)
        response.raise_for_status()
        target.write_bytes(response.content)
    font = TTFont(target)
    axes = {axis.axisTag for axis in font["fvar"].axes} if "fvar" in font else set()
    if "wght" in axes:
        font = instantiateVariableFont(font, {"wght": weight}, inplace=True)
    return font


def outline(font: TTFont, text: str) -> dict:
    upem = font["head"].unitsPerEm
    glyphset = font.getGlyphSet()
    cmap = font.getBestCmap()
    hmtx = font["hmtx"]
    pen = SVGPathPen(glyphset)
    x = 0.0
    for char in text:
        glyph_name = cmap.get(ord(char))
        if glyph_name is None:
            raise ValueError(f"Glifo no disponible para {char!r}")
        # Cada glifo se dibuja desplazado por su avance acumulado; sin esta
        # transacción todas las letras se superponen en el origen.
        glyphset[glyph_name].draw(TransformPen(pen, (1, 0, 0, 1, x, 0)))
        x += hmtx[glyph_name][0]
    d = " ".join(pen._commands)
    return {"d": d, "width": round(x, 2), "upem": upem, "text": text}


def main() -> None:
    svg = ISOTIPO.read_text(encoding="utf-8")
    paths = re.findall(r'<path d="([^"]+)" fill="url\(#([^)]+)\)"', svg)
    if len(paths) != 2:
        raise SystemExit("No se pudieron extraer las dos rutas del isotipo maestro")
    gradients = dict(re.findall(r'<linearGradient id="([^"]+)"[^>]*>(.*?)</linearGradient>', svg, re.S))
    for key in gradients:
        stops = re.findall(r'<stop offset="([^"]+)" stop-color="([^"]+)"', gradients[key])
        gradients[key] = [
            {"offset": offset.replace('"', ""), "color": color}
            for offset, color in stops
        ]

    montserrat = load_font("montserrat", 800)
    inter = load_font("inter", 500)
    data = {
        "isotipo": {
            "viewBox": [0, 0, 145, 120],
            "paths": [{"d": d, "fill": fill} for d, fill in paths],
            "gradients": gradients,
        },
        "wordmark": {
            "sederg": outline(montserrat, "SEDERG"),
            "pay": outline(montserrat, "PAY"),
        },
        "tagline": outline(inter, "Tu remesa, más cerca."),
    }
    OUT.parent.mkdir(parents=True, exist_ok=True)
    OUT.write_text(json.dumps(data, ensure_ascii=False, separators=(",", ":")), encoding="utf-8")
    print(f"OK: {OUT} ({OUT.stat().st_size} bytes)")


if __name__ == "__main__":
    sys.exit(main())
