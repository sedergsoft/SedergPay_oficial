"""Genera el mapa vectorial de SEDERG_PAY desde el arte aprobado en PNG.

La fuente es el PNG del isotipo guardado en
`identidad visual/SEDERG_PAY_Master_Contornos_Corregidos/sedergpay.png`, tal
como queda encapsulado en `.../_raster_embedded_backup/isotipo_master-raster.svg`.
El PNG se separa en las dos familias de color (azul y rojo), se traza con
potrace y se normaliza al viewBox 145x120 que usa el componente `Logo`.

El wordmark y el lema se conservan del `brand-paths.json` existente: sus
contornos Montserrat/Inter ya están aprobados y no dependen de descargas de
fuentes para regenerar la marca.

Uso: python frontend/scripts/generate_brand_paths.py
Requiere: numpy, Pillow y potrace.
"""

from __future__ import annotations

import base64
import io
import json
import re
import sys
from pathlib import Path

import numpy as np
import potrace
from PIL import Image, ImageFilter

ROOT = Path(__file__).resolve().parents[2]
MASTERS = ROOT / "identidad visual" / "SEDERG_PAY_Master_Contornos_Corregidos"
BACKUP = MASTERS / "_raster_embedded_backup" / "isotipo_master-raster.svg"
SOURCE_PNG = MASTERS / "sedergpay.png"
OUT = ROOT / "frontend" / "src" / "brand" / "brand-paths.json"

VIEWBOX = (0.0, 0.0, 145.0, 120.0)
VARIANT_COLORS = {
    "isotipo_azul.svg": "#102A56",
    "isotipo_blanco.svg": "#FFFFFF",
    "isotipo_gris.svg": "#667085",
    "isotipo_negro.svg": "#000000",
}


def load_source_image() -> Image.Image:
    """Toma el PNG aprobado, de la copia SVG o del archivo suelto."""
    if BACKUP.is_file():
        markup = BACKUP.read_text(encoding="utf-8")
        images = re.findall(r'href="data:image/png;base64,([^"]+)"', markup)
        if images:
            raw = base64.b64decode(max(images, key=len))
            image = Image.open(io.BytesIO(raw)).convert("RGBA")
            if image.width > 200 and image.height > 200:
                return image
    if not SOURCE_PNG.is_file():
        raise SystemExit(f"No se encontró la fuente de marca: {SOURCE_PNG}")
    return Image.open(SOURCE_PNG).convert("RGBA")


def normalized_geometry(image: Image.Image) -> tuple[np.ndarray, float, float]:
    """Recorta al alfa y ajusta al viewBox sin deformar la proporción."""
    bbox = image.getchannel("A").getbbox()
    if bbox is None:
        raise SystemExit("La imagen de marca no tiene píxeles visibles")
    cropped = np.array(image.crop(bbox))
    _, _, view_w, view_h = VIEWBOX
    height, width = cropped.shape[:2]
    scale = min(view_w / width, view_h / height)
    offset_x = (view_w - width * scale) / 2
    offset_y = (view_h - height * scale) / 2
    return cropped, scale, (offset_x, offset_y)


def color_masks(pixels: np.ndarray) -> dict[str, np.ndarray]:
    red, green, blue, alpha = [pixels[..., i].astype(np.int16) for i in range(4)]
    opaque = alpha > 128
    return {
        "b": opaque & (blue > red * 1.15) & (blue > green * 1.05),
        "r": opaque & (red > blue * 1.2) & (red > green * 1.2),
    }


def gradient_stops(pixels: np.ndarray, mask: np.ndarray) -> list[dict[str, str]]:
    """Cuatro colores representativos por luminancia dentro de cada ribbons."""
    samples = pixels[mask][:, :3].astype(float)
    luminance = samples @ np.array([0.2126, 0.7152, 0.0722])
    limits = np.percentile(luminance, [5, 25, 50, 75, 95])
    stops = []
    for index in range(4):
        band = samples[(luminance >= limits[index]) & (luminance < limits[index + 1])]
        if len(band) == 0:
            band = samples[np.argsort(np.abs(luminance - (limits[index] + limits[index + 1]) / 2))[:1]]
        color = np.median(band, axis=0).astype(int)
        stops.append({
            "offset": f"{index / 3:.3f}" if index else "0",
            "color": "#{:02X}{:02X}{:02X}".format(*color),
        })
    stops[-1]["offset"] = "1"
    return stops


def trace_path(mask: np.ndarray, scale: float, offset: tuple[float, float]) -> str:
    """Convierte la máscara en contornos Bézier con potrace."""
    smooth = Image.fromarray((mask * 255).astype(np.uint8)).filter(ImageFilter.MedianFilter(3))
    # potrace invierte la entrada: background=True, trazo=True.
    bitmap = potrace.Bitmap(np.array(smooth) < 128)
    curves = bitmap.trace(turdsize=24, alphamax=1.0, opticurve=True, opttolerance=0.2).curves

    def point(value) -> tuple[float, float]:
        return offset[0] + value.x * scale, offset[1] + value.y * scale

    def format_point(value: tuple[float, float]) -> str:
        return f"{value[0]:.2f} {value[1]:.2f}"

    result = []
    for curve in curves:
        x, y = point(curve.start_point)
        commands = [f"M{format_point((x, y))}"]
        for segment in curve:
            if segment.is_corner:
                corner = point(segment.c)
                x, y = point(segment.end_point)
                commands.append(f"L{format_point(corner)}L{format_point((x, y))}")
            else:
                control1 = point(segment.c1)
                control2 = point(segment.c2)
                x, y = point(segment.end_point)
                commands.append(
                    f"C{format_point(control1)} {format_point(control2)} {format_point((x, y))}"
                )
        commands.append("Z")
        result.append("".join(commands))
    return " ".join(result)


def defs_markup(gradients: dict[str, list[dict[str, str]]]) -> str:
    body = "".join(
        '<linearGradient id="{}" x1="0" y1="0" x2="1" y2="1">{}</linearGradient>'.format(
            name,
            "".join(
                f'<stop offset="{stop["offset"]}" stop-color="{stop["color"]}"/>'
                for stop in stops
            ),
        )
        for name, stops in gradients.items()
    )
    return f"<defs>{body}</defs>"


def svg_markup(paths: list[dict[str, str]], gradients: dict[str, list[dict[str, str]]], fill: str | None = None) -> str:
    defs = defs_markup(gradients) if fill is None else ""
    body = "".join(
        f'<path d="{item["d"]}" fill="{fill or f"url(#{item["fill"]})"}"/>'
        for item in paths
    )
    width, height = int(VIEWBOX[2]), int(VIEWBOX[3])
    return (
        f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 {width} {height}" '
        f'width="{width}" height="{height}">{defs}{body}</svg>'
    )


def main() -> None:
    image = load_source_image()
    pixels, scale, offset = normalized_geometry(image)
    masks = color_masks(pixels)
    gradients = {name: gradient_stops(pixels, mask) for name, mask in masks.items()}
    paths = [
        {"d": trace_path(mask, scale, offset), "fill": name}
        for name, mask in masks.items()
    ]

    if OUT.is_file():
        data = json.loads(OUT.read_text(encoding="utf-8"))
    else:
        raise SystemExit(f"Falta el mapa base con wordmark/lema: {OUT}")
    data["isotipo"] = {
        "viewBox": list(VIEWBOX),
        "paths": paths,
        "gradients": gradients,
    }
    OUT.write_text(json.dumps(data, ensure_ascii=False, separators=(",", ":")), encoding="utf-8")

    (MASTERS / "isotipo_master.svg").write_text(svg_markup(paths, gradients), encoding="utf-8")
    for filename, color in VARIANT_COLORS.items():
        (MASTERS / filename).write_text(svg_markup(paths, gradients, fill=color), encoding="utf-8")

    sizes = ", ".join(f"{item['fill']}={len(item['d'])} chars" for item in paths)
    print(f"OK: {OUT.name} y 5 maestros SVG generados desde {SOURCE_PNG.name} ({sizes})")


if __name__ == "__main__":
    sys.exit(main())
