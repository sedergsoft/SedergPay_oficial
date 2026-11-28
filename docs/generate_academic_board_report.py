# -*- coding: utf-8 -*-
"""Genera el informe para junta académica de SEDERG_PAY en DOCX (es / ru).

Uso:
    python docs/generate_academic_board_report.py            # ambos idiomas
    python docs/generate_academic_board_report.py es         # solo español
    python docs/generate_academic_board_report.py ru         # solo ruso
"""
from __future__ import annotations

import importlib
import os
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.dirname(HERE)
sys.path.insert(0, HERE)
sys.path.insert(0, os.path.join(HERE, "academic_report"))

from doc_common import (  # noqa: E402
    KPI,
    P,
    SPACER,
    TOC,
    add_cover,
    new_document,
    set_core_properties,
    setup_header_footer,
)
from blocks import render_blocks  # noqa: E402

IMG_DIR = os.path.join(HERE, "academic_report", "img")

MODULES = {
    "es": ["content_es_1", "content_es_2", "content_es_3"],
    "ru": ["content_ru_1", "content_ru_2", "content_ru_3"],
}

OUTPUTS = {
    "es": os.path.join(ROOT, "SEDERG_PAY_Informe_Junta_Academica_ES.docx"),
    "ru": os.path.join(ROOT, "SEDERG_PAY_Informe_Junta_Academica_RU.docx"),
}

# ---------------------------------------------------------------------------
# Textos de portada y control del documento
# ---------------------------------------------------------------------------
FRONT = {
    "es": {
        "kicker": "SEDERG_PAY · Documentación académica",
        "title": "SEDERG_PAY",
        "subtitle": "Plataforma de remesas Rusia–Cuba\nInforme técnico para junta académica",
        "doc_type": "Informe de diseño, implementación y explotación del sistema",
        "meta": [
            ("Documento", "Informe para junta académica"),
            ("Versión", "1.0 (definitiva)"),
            ("Fecha", "17 de noviembre de 2026"),
            ("Idioma", "Español"),
            ("Ámbito", "Diseño conceptual, lógico y físico · Implementación · Operación"),
            ("Clasificación", "Uso académico e interno"),
            ("Autor", "Equipo SEDERG_PAY"),
        ],
        "footer": (
            "Documento preparado para evaluación académica. Refleja el estado verificado del "
            "sistema en la fecha indicada e identifica de forma explícita los componentes "
            "diferidos y las limitaciones de preparación para producción."
        ),
        "control_h1": "CONTROL DEL DOCUMENTO",
        "control_intro": (
            "Este apartado identifica el documento, su propósito, su historial de versiones y "
            "las convenciones de lectura empleadas en el resto del informe."
        ),
        "ident_h2": "Identificación",
        "ident_rows": [
            ["Título", "SEDERG_PAY — Informe técnico para junta académica"],
            ["Tipo de documento", "Informe académico-técnico de sistema de información"],
            ["Versión", "1.0"],
            ["Estado", "Definitiva para evaluación"],
            ["Fecha de emisión", "17 de noviembre de 2026"],
            ["Idiomas", "Español y ruso (dos ediciones equivalentes)"],
            ["Objeto del sistema", "Plataforma de remesas transfronterizas Rusia–Cuba"],
            ["Dominio técnico", "Yii2 / PHP 8.3 · PostgreSQL 17 · React 18 · Docker Compose"],
            ["Entorno descrito", "Producción controlada con proveedor bancario en modo sandbox"],
        ],
        "purpose_h2": "Propósito y alcance del documento",
        "purpose": [
            "El documento responde a un encargo de evaluación académica estructurado en seis "
            "capítulos y treinta y seis apartados numerados. Expone el sistema con el rigor de "
            "un trabajo de diseño de bases de datos y de ingeniería de software: formulación "
            "del encargo, requisitos, modelo conceptual-informacional, diseño conceptual, "
            "diseño lógico y diseño físico.",
            "Se ha procurado que cada afirmación técnica sea verificable. Cuando una capacidad "
            "está implementada y comprobada en el entorno de ejecución se indica como "
            "«implementado»; cuando depende de un proveedor simulado se indica «sandbox»; y "
            "cuando ha sido aplazada por decisión del patrocinador se indica «diferido». Esta "
            "distinción es deliberada y atravesará todo el informe.",
        ],
        "versions_h2": "Historial de versiones",
        "versions": [
            ["1.0", "17/11/2026", "Emisión inicial completa", "Equipo SEDERG_PAY"],
        ],
        "conv_h2": "Convenciones de lectura",
        "conventions": [
            "Los identificadores técnicos —nombres de tablas, columnas, rutas, códigos de "
            "estado y claves de configuración— se reproducen en su forma literal, en "
            "minúsculas y con guion bajo, para permitir su localización directa en el código.",
            "Las cifras de volumen y de tamaño corresponden a mediciones reales efectuadas "
            "sobre la base de datos de producción el 17 de noviembre de 2026.",
            "Los apartados se numeran de forma jerárquica (capítulo, sección, subsección) y "
            "conservan la numeración del encargo original.",
            "Las figuras se numeran por capítulo y las tablas se presentan sin numeración "
            "explícita, encabezadas por su título descriptivo.",
        ],
        "access_h2": "Acceso de evaluación",
        "access_intro": (
            "Para la revisión del tribunal se habilita una cuenta administrativa de "
            "demostración sobre el entorno de producción controlada. Es una cuenta de "
            "evaluación: debe rotarse o deshabilitarse antes de cualquier operación con "
            "clientes reales."
        ),
        "access_rows": [
            ["API de producción", "https://5-22-219-30.sslip.io"],
            ["Aplicación web", "https://sedergsoft.github.io/SedergPay_oficial/"],
            ["Cuenta de administración", "admin@sederg.test"],
            ["Contraseña de evaluación", "SedergAdmin2026!"],
            ["Rol asociado", "admin (panel administrativo completo)"],
            ["Recomendación", "Rotar la credencial al finalizar la evaluación académica"],
        ],
        "toc_h1": "ÍNDICE GENERAL",
        "toc_intro": (
            "El índice recoge la estructura completa del informe con la numeración exigida por "
            "el encargo."
        ),
        "header_left": "SEDERG_PAY",
        "header_right": "Informe para junta académica · v1.0",
        "footer_left": "SEDERG_PAY · Informe académico",
        "doc_title": "SEDERG_PAY — Informe técnico para junta académica",
        "doc_subject": "Diseño, implementación y explotación de una plataforma de remesas Rusia–Cuba",
        "doc_keywords": "SEDERG_PAY; remesas; PostgreSQL; Yii2; СБП; C2P; KYC; diseño de bases de datos; informe académico",
        "doc_comments": "Informe académico en español. Versión 1.0 del 17 de noviembre de 2026.",
        "kpi_labels": [
            ("39", "tablas en producción"),
            ("6", "capítulos"),
            ("36", "apartados numerados"),
            ("5", "figuras técnicas"),
        ],
    },
    "ru": {
        "kicker": "SEDERG_PAY · Академическая документация",
        "title": "SEDERG_PAY",
        "subtitle": "Платформа денежных переводов Россия–Куба\nНаучно-технический отчёт для академического совета",
        "doc_type": "Отчёт о проектировании, реализации и эксплуатации системы",
        "meta": [
            ("Документ", "Отчёт для академического совета"),
            ("Версия", "1.0 (итоговая)"),
            ("Дата", "17 ноября 2026 г."),
            ("Язык", "Русский"),
            ("Объём", "Концептуальное, логическое и физическое проектирование · Реализация · Эксплуатация"),
            ("Классификация", "Академическое и внутреннее использование"),
            ("Автор", "Команда SEDERG_PAY"),
        ],
        "footer": (
            "Документ подготовлен для академической оценки. Он отражает проверенное состояние "
            "системы на указанную дату и явно определяет отложенные компоненты и ограничения "
            "готовности к промышленной эксплуатации."
        ),
        "control_h1": "КОНТРОЛЬ ДОКУМЕНТА",
        "control_intro": (
            "В данном разделе определяются документ, его назначение, история версий и "
            "соглашения об обозначениях, принятые в остальной части отчёта."
        ),
        "ident_h2": "Идентификация",
        "ident_rows": [
            ["Наименование", "SEDERG_PAY — научно-технический отчёт для академического совета"],
            ["Тип документа", "Академический и технический отчёт об информационной системе"],
            ["Версия", "1.0"],
            ["Статус", "Итоговая для оценки"],
            ["Дата выпуска", "17 ноября 2026 г."],
            ["Языки", "Русский и испанский (два эквивалентных издания)"],
            ["Объект системы", "Платформа трансграничных денежных переводов Россия–Куба"],
            ["Технологический домен", "Yii2 / PHP 8.3 · PostgreSQL 17 · React 18 · Docker Compose"],
            ["Описываемая среда", "Контролируемая эксплуатация с банковским провайдером в режиме sandbox"],
        ],
        "purpose_h2": "Назначение и объём документа",
        "purpose": [
            "Документ отвечает на задание академической оценки, структурированное в шесть "
            "глав и тридцать шесть пронумерованных разделов. Система излагается с "
            "тщательностью, принятой в работах по проектированию баз данных и программной "
            "инженерии: постановка задачи, требования, концептуально-информационная модель, "
            "концептуальное проектирование, логическое проектирование и физическое "
            "проектирование.",
            "Каждое техническое утверждение стремится быть проверяемым. Если возможность "
            "реализована и проверена в среде исполнения, указывается «реализовано»; если она "
            "зависит от имитирующего провайдера — «sandbox»; если она отложена решением "
            "заказчика — «отложено». Это различие проведено сознательно и проходит через "
            "весь отчёт.",
        ],
        "versions_h2": "История версий",
        "versions": [
            ["1.0", "17.11.2026", "Первоначальный полный выпуск", "Команда SEDERG_PAY"],
        ],
        "conv_h2": "Соглашения об обозначениях",
        "conventions": [
            "Технические идентификаторы — имена таблиц, столбцов, маршрутов, кодов состояния "
            "и ключей конфигурации — приводятся в буквальном виде, строчными буквами и с "
            "подчёркиванием, что позволяет находить их непосредственно в коде.",
            "Показатели объёма и размера соответствуют реальным измерениям, выполненным по "
            "производственной базе данных 17 ноября 2026 г.",
            "Разделы нумеруются иерархически (глава, раздел, подраздел) и сохраняют "
            "нумерацию исходного задания.",
            "Рисунки нумеруются по главам; таблицы приводятся без явной нумерации и "
            "сопровождаются описательным заголовком.",
        ],
        "access_h2": "Доступ для оценки",
        "access_intro": (
            "Для рассмотрения советом в контролируемой производственной среде "
            "предоставляется демонстрационная административная учётная запись. Это "
            "учётная запись для оценки: она должна быть ротирована или отключена до начала "
            "любой работы с реальными клиентами."
        ),
        "access_rows": [
            ["Производственный API", "https://5-22-219-30.sslip.io"],
            ["Веб-приложение", "https://sedergsoft.github.io/SedergPay_oficial/"],
            ["Административная учётная запись", "admin@sederg.test"],
            ["Пароль для оценки", "SedergAdmin2026!"],
            ["Связанная роль", "admin (полная административная панель)"],
            ["Рекомендация", "Ротировать учётные данные по завершении академической оценки"],
        ],
        "toc_h1": "ОГЛАВЛЕНИЕ",
        "toc_intro": (
            "Оглавление отражает полную структуру отчёта с нумерацией, требуемой заданием."
        ),
        "header_left": "SEDERG_PAY",
        "header_right": "Отчёт для академического совета · версия 1.0",
        "footer_left": "SEDERG_PAY · Академический отчёт",
        "doc_title": "SEDERG_PAY — научно-технический отчёт для академического совета",
        "doc_subject": "Проектирование, реализация и эксплуатация платформы переводов Россия–Куба",
        "doc_keywords": "SEDERG_PAY; денежные переводы; PostgreSQL; Yii2; СБП; C2P; KYC; проектирование баз данных; академический отчёт",
        "doc_comments": "Академический отчёт на русском языке. Версия 1.0 от 17 ноября 2026 г.",
        "kpi_labels": [
            ("39", "таблиц в эксплуатации"),
            ("6", "глав"),
            ("36", "пронумерованных разделов"),
            ("5", "технических схем"),
        ],
    },
}


def load_blocks(lang: str):
    blocks = []
    for name in MODULES[lang]:
        module = importlib.import_module(name)
        importlib.reload(module)
        blocks.extend(module.BLOCKS)
    return blocks


def resolve_images(blocks):
    """Convierte los nombres de figura en rutas absolutas dentro de img/."""
    resolved = []
    for block in blocks:
        if block[0] == "image":
            path = block[1]
            if not os.path.isabs(path):
                path = os.path.join(IMG_DIR, path)
            block = ("image", path) + tuple(block[2:])
        resolved.append(block)
    return resolved


def toc_entries(blocks, front):
    entries = [
        (0, front["control_h1"]),
        (0, front["toc_h1"]),
    ]
    for block in blocks:
        if block[0] == "h1":
            entries.append((0, block[1]))
        elif block[0] == "h2":
            entries.append((1, block[1]))
        elif block[0] == "h3":
            entries.append((2, block[1]))
    return entries


def build(lang: str) -> str:
    front = FRONT[lang]
    blocks = resolve_images(load_blocks(lang))

    doc = new_document()
    setup_header_footer(
        doc.sections[0],
        header_left=front["header_left"],
        header_right=front["header_right"],
        footer_left=front["footer_left"],
    )
    set_core_properties(
        doc,
        title=front["doc_title"],
        subject=front["doc_subject"],
        keywords=front["doc_keywords"],
        comments=front["doc_comments"],
    )

    add_cover(
        doc,
        doc_kicker=front["kicker"],
        title=front["title"],
        subtitle=front["subtitle"],
        doc_type=front["doc_type"],
        meta=front["meta"],
        footer_note=front["footer"],
    )

    # ---------------------------------------------------------------- Control
    render_blocks(doc, [
        ("h1", front["control_h1"], False),
        ("p", front["control_intro"]),
        ("kpi", front["kpi_labels"]),
        ("h2", front["ident_h2"]),
        ("tbl", {"headers": (["Elemento", "Valor"] if lang == "es"
                             else ["Элемент", "Значение"]),
                 "rows": front["ident_rows"], "widths": [4.6, 11.9], "font": 8.6,
                 "first_bold": True}),
        ("spacer", 4),
        ("h2", front["purpose_h2"]),
    ] + [("p", text) for text in front["purpose"]] + [
        ("h2", front["versions_h2"]),
        ("tbl", {"headers": (["Versión", "Fecha", "Descripción", "Autor"] if lang == "es"
                             else ["Версия", "Дата", "Описание", "Автор"]),
                 "rows": front["versions"], "widths": [2.0, 3.0, 8.0, 3.6], "font": 8.6,
                 "center": (0, 1)}),
        ("spacer", 4),
        ("h2", front["conv_h2"]),
        ("bul", front["conventions"]),
        ("spacer", 4),
        ("h2", front["access_h2"]),
        ("p", front["access_intro"]),
        ("tbl", {"headers": (["Elemento", "Valor"] if lang == "es"
                             else ["Элемент", "Значение"]),
                 "rows": front["access_rows"], "widths": [5.4, 11.1], "font": 8.6,
                 "first_bold": True}),
    ])

    # ---------------------------------------------------------------- TOC
    render_blocks(doc, [
        ("h1", front["toc_h1"]),
        ("p", front["toc_intro"]),
    ])
    TOC(doc, toc_entries(blocks, front))

    # ---------------------------------------------------------------- Cuerpo
    render_blocks(doc, blocks)

    out = OUTPUTS[lang]
    doc.save(out)
    return out


def main(argv) -> int:
    langs = [a for a in argv if a in ("es", "ru")] or ["es", "ru"]
    for lang in langs:
        try:
            path = build(lang)
        except ModuleNotFoundError as exc:
            print(f"[{lang}] omitido: {exc}")
            continue
        size = os.path.getsize(path)
        print(f"[{lang}] ok {path} ({size / 1024:.0f} kB)")
    return 0


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
