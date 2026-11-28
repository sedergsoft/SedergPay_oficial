# -*- coding: utf-8 -*-
"""Renderizador de bloques para los informes académicos de SEDERG_PAY.

Los contenidos se declaran como listas de tuplas (tipo, ...) y este módulo los
traduce al documento Word reutilizando el sistema de diseño de ``doc_common``.
"""
from __future__ import annotations

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from doc_common import (  # noqa: E402
    BLUE,
    BLUE_HEX,
    BUL,
    CALL,
    CODE,
    H1,
    H2,
    H3,
    IMAGE,
    KPI,
    NOTE,
    P,
    SPACER,
    STEPS,
    TBL,
)


def render_blocks(doc, blocks) -> None:
    """Recorre la lista de bloques y los escribe en ``doc``."""
    for block in blocks:
        kind = block[0]

        if kind == "h1":
            H1(doc, block[1], page_break=block[2] if len(block) > 2 else True)

        elif kind == "h2":
            H2(doc, block[1])

        elif kind == "h3":
            H3(doc, block[1])

        elif kind == "p":
            P(doc, block[1], align="justify")

        elif kind == "lead":
            P(doc, block[1], bold=True, color=BLUE, align="justify")

        elif kind == "bul":
            BUL(doc, block[1])

        elif kind == "bul2":
            BUL(doc, block[1], level=1)

        elif kind == "num":
            STEPS(doc, block[1])

        elif kind == "tbl":
            spec = block[1]
            TBL(
                doc,
                spec["headers"],
                spec["rows"],
                widths=spec.get("widths"),
                font_size=spec.get("font", 8.7),
                header_fill=spec.get("fill", BLUE_HEX),
                first_col_bold=spec.get("first_bold", False),
                align_center_cols=spec.get("center", ()),
            )
            SPACER(doc, 3)

        elif kind == "code":
            CODE(doc, block[1])

        elif kind == "call":
            CALL(doc, block[1], block[2])

        elif kind == "note":
            NOTE(doc, block[1])

        elif kind == "image":
            IMAGE(doc, block[1], block[2] if len(block) > 2 else None,
                  width_cm=block[3] if len(block) > 3 else 16.5)

        elif kind == "kpi":
            KPI(doc, block[1])

        elif kind == "spacer":
            SPACER(doc, block[1] if len(block) > 1 else 6)

        elif kind == "pagebreak":
            doc.add_page_break()

        else:  # pragma: no cover - error de programación
            raise ValueError(f"Bloque desconocido: {kind}")


# ---------------------------------------------------------------------------
# Constructores de bloques (azúcar sintáctico para los módulos de contenido)
# ---------------------------------------------------------------------------
def h1(text, page_break=True):
    return ("h1", text, page_break)


def h2(text):
    return ("h2", text)


def h3(text):
    return ("h3", text)


def p(text):
    return ("p", text)


def lead(text):
    return ("lead", text)


def bul(*items):
    return ("bul", list(items))


def bul2(*items):
    return ("bul2", list(items))


def num(*items):
    return ("num", list(items))


def tbl(headers, rows, widths=None, font=8.6, first_bold=False, center=(), fill=None):
    spec = {"headers": headers, "rows": rows, "font": font,
            "first_bold": first_bold, "center": center}
    if widths:
        spec["widths"] = widths
    if fill:
        spec["fill"] = fill
    return ("tbl", spec)


def code(text):
    return ("code", text)


def call(title, body):
    return ("call", title, body)


def note(text):
    return ("note", text)


def img(path, caption=None, width=16.5):
    return ("image", path, caption, width)


def kpi(items):
    return ("kpi", items)


def spacer(points=6):
    return ("spacer", points)


def pagebreak():
    return ("pagebreak",)
