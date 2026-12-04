# -*- coding: utf-8 -*-
"""Genera los diagramas PNG del informe académico de SEDERG_PAY.

Los rótulos se parametrizan por idioma (es/ru). Se usa DejaVu Sans, que incluye
glifos cirílicos, y se exporta a 200 ppp para impresión.
"""
from __future__ import annotations

import os

import matplotlib

matplotlib.use("Agg")

import matplotlib.pyplot as plt  # noqa: E402
from matplotlib.patches import FancyArrowPatch, FancyBboxPatch  # noqa: E402

HERE = os.path.dirname(os.path.abspath(__file__))
OUT = os.path.join(HERE, "img")

NAVY = "#10264D"
BLUE = "#0B4F9C"
CYAN = "#00AEEF"
LIGHT = "#E8F1FA"
LIGHTER = "#F5F8FC"
BORDER = "#C9D6E6"
GRAY = "#5B6779"
GREEN = "#00A55A"
AMBER = "#B26A00"
RED = "#E53935"
VIOLET = "#6D4FC4"

plt.rcParams["font.family"] = "DejaVu Sans"


# ---------------------------------------------------------------------------
# Utilidades de dibujo
# ---------------------------------------------------------------------------
def _box(ax, x, y, w, h, title, lines=(), fill=LIGHT, edge=BLUE, title_color=NAVY,
         fs_title=8.0, fs_body=6.4, line_step=0.0272, pad_top=0.062):
    patch = FancyBboxPatch(
        (x, y), w, h,
        boxstyle="round,pad=0.004,rounding_size=0.018",
        linewidth=1.0, edgecolor=edge, facecolor=fill, zorder=2,
    )
    ax.add_patch(patch)
    ax.text(x + w / 2, y + h - 0.016, title, ha="center", va="top",
            fontsize=fs_title, color=title_color, fontweight="bold", zorder=3,
            linespacing=1.12)
    ax.plot([x + 0.008, x + w - 0.008], [y + h - 0.042, y + h - 0.042],
            color=edge, linewidth=0.7, zorder=3)
    for index, line in enumerate(lines):
        ax.text(x + 0.012, y + h - pad_top - index * line_step, line, ha="left", va="top",
                fontsize=fs_body, color="#26313F", zorder=3)
    return patch


def _arrow(ax, p1, p2, label=None, color=GRAY, style="-|>", rad=0.0, fs=6.3,
           lw=1.0, dashed=False, label_offset=(0.0, 0.0), ha="center"):
    arrow = FancyArrowPatch(
        p1, p2, arrowstyle=style, mutation_scale=9, linewidth=lw,
        color=color, connectionstyle=f"arc3,rad={rad}", zorder=1,
        linestyle=(0, (4, 3)) if dashed else "-",
    )
    ax.add_patch(arrow)
    if label:
        mx = (p1[0] + p2[0]) / 2 + label_offset[0]
        my = (p1[1] + p2[1]) / 2 + label_offset[1]
        ax.text(mx, my, label, fontsize=fs, color=color, ha=ha, va="center",
                bbox=dict(boxstyle="round,pad=0.16", fc="white", ec="none", alpha=0.9), zorder=4)


def _canvas(width=13.0, height=8.4):
    fig, ax = plt.subplots(figsize=(width, height))
    ax.set_xlim(0, 1)
    ax.set_ylim(0, 1)
    ax.axis("off")
    fig.subplots_adjust(left=0.004, right=0.996, top=0.996, bottom=0.004)
    return fig, ax


def _save(fig, name):
    os.makedirs(OUT, exist_ok=True)
    path = os.path.join(OUT, name)
    fig.savefig(path, dpi=200, facecolor="white")
    plt.close(fig)
    return path


# ---------------------------------------------------------------------------
# 1. Casos de uso
# ---------------------------------------------------------------------------
UC = {
    "es": {
        "actors": {
            "cliente": "Cliente\n(remitente)",
            "admin": "Administrador",
            "analista": "Analista de\ncumplimiento",
            "banco": "Servicio bancario\nexterno (sandbox)",
        },
        "system": "SEDERG_PAY — plataforma de remesas",
        "uc": [
            "Registrarse y verificar\ncorreo electrónico",
            "Iniciar sesión /\nsegundo factor",
            "Gestionar perfil y\nbeneficiarios",
            "Presentar KYC y\ndocumentos",
            "Cotizar tipo de cambio\ny comisión",
            "Crear orden de remesa",
            "Generar orden de pago\n(QR СБП / EnZona)",
            "Consultar estado y\nnotificaciones",
            "Revisar casos KYC",
            "Configurar tasas,\nmétodos y parámetros",
            "Conciliar depósitos\ny pagos",
            "Consultar auditoría\ny reportes",
            "Revisar cumplimiento\nde remesas",
            "Aprobar / rechazar\noperación",
            "Confirmar depósito\n(simulado / webhook)",
        ],
    },
    "ru": {
        "actors": {
            "cliente": "Клиент\n(отправитель)",
            "admin": "Администратор",
            "analista": "Аналитик\nкомплаенса",
            "banco": "Внешний банковский\nсервис (sandbox)",
        },
        "system": "SEDERG_PAY — платформа денежных переводов",
        "uc": [
            "Регистрация и\nподтверждение e-mail",
            "Вход в систему /\nвторой фактор",
            "Профиль и\nполучатели",
            "Подача KYC и\nдокументов",
            "Расчёт курса\nи комиссии",
            "Создание перевода",
            "Формирование платёжного\nпоручения (QR СБП / EnZona)",
            "Просмотр статуса\nи уведомлений",
            "Проверка KYC-дел",
            "Настройка курсов,\nметодов и параметров",
            "Сверка депозитов\nи выплат",
            "Просмотр аудита\nи отчётов",
            "Проверка комплаенса\nпереводов",
            "Одобрение / отклонение\nоперации",
            "Подтверждение депозита\n(симуляция / webhook)",
        ],
    },
}


def diagram_use_cases(lang="es"):
    L = UC[lang]
    fig, ax = _canvas(13.8, 9.2)

    ax.add_patch(FancyBboxPatch((0.255, 0.055), 0.535, 0.865,
                                boxstyle="round,pad=0.005,rounding_size=0.02",
                                linewidth=1.4, edgecolor=NAVY, facecolor="#FBFCFE", zorder=0))
    ax.text(0.5225, 0.950, L["system"], ha="center", va="center", fontsize=10.5,
            color=NAVY, fontweight="bold")

    rows = [0.855, 0.748, 0.641, 0.534, 0.427, 0.320, 0.213, 0.106]
    w, h = 0.205, 0.084
    cols = {"cliente": 0.283, "staff": 0.555}
    centres = {}
    for index, label in enumerate(L["uc"]):
        if index < 8:
            cx, cy = cols["cliente"], rows[index]
        else:
            cx, cy = cols["staff"], rows[index - 8]
        ax.add_patch(FancyBboxPatch((cx, cy - h / 2), w, h,
                                    boxstyle="round,pad=0.003,rounding_size=0.040",
                                    linewidth=0.9, edgecolor=BLUE, facecolor=LIGHT, zorder=2))
        ax.text(cx + w / 2, cy, label, ha="center", va="center",
                fontsize=6.6, color="#16233A", zorder=3, linespacing=1.15)
        centres[index] = (cx, cy)

    def actor(x, y, label):
        ax.add_patch(plt.Circle((x, y + 0.028), 0.0095, color=NAVY, zorder=3))
        ax.plot([x, x], [y + 0.019, y - 0.006], color=NAVY, linewidth=1.6, zorder=3)
        ax.plot([x - 0.012, x + 0.012], [y + 0.010, y + 0.010], color=NAVY, linewidth=1.6, zorder=3)
        ax.plot([x, x - 0.010], [y - 0.006, y - 0.023], color=NAVY, linewidth=1.6, zorder=3)
        ax.plot([x, x + 0.010], [y - 0.006, y - 0.023], color=NAVY, linewidth=1.6, zorder=3)
        ax.text(x, y - 0.050, label, ha="center", va="top", fontsize=7.0,
                color=NAVY, fontweight="bold", linespacing=1.15)

    actor(0.105, 0.500, L["actors"]["cliente"])
    actor(0.905, 0.720, L["actors"]["admin"])
    actor(0.905, 0.300, L["actors"]["analista"])
    actor(0.905, 0.110, L["actors"]["banco"])

    def link(p1, p2):
        ax.plot([p1[0], p2[0]], [p1[1], p2[1]], color=GRAY, linewidth=0.75, zorder=1)

    for idx in range(8):
        cx, cy = centres[idx]
        link((0.122, 0.492), (cx - 0.006, cy))
    for idx in (8, 9, 10, 11):
        cx, cy = centres[idx]
        link((0.888, 0.712), (cx + w + 0.006, cy))
    for idx in (12, 13):
        cx, cy = centres[idx]
        link((0.888, 0.292), (cx + w + 0.006, cy))
    cx, cy = centres[14]
    link((0.888, 0.120), (cx + w + 0.006, cy))

    return _save(fig, f"use_cases_{lang}.png")


# ---------------------------------------------------------------------------
# 2. Ciclo de vida
# ---------------------------------------------------------------------------
LC = {
    "es": {
        "states": [
            ("awaiting_payment", "Esperando\ndepósito"),
            ("compliance_review", "Revisión de\ncumplimiento"),
            ("approved", "Aprobada"),
            ("funds_confirmed", "Fondos\nconfirmados"),
            ("payout_pending", "Pago en\nproceso"),
            ("paid", "Pagada"),
            ("reconciliation_pending", "Conciliación\npendiente"),
            ("completed", "Completada"),
        ],
        "rejected": "Rechazada",
        "cancelled": "Cancelada",
        "payout_failed": "Pago\nfallido",
        "rec_exc": "Excepción de\nconciliación",
        "initial": "Estado inicial",
        "note": "Las transiciones no permitidas son rechazadas por RemittanceStateMachine (código de dominio).",
        "expiry": "expiración de la ventana de pago",
        "retry": "reintento",
    },
    "ru": {
        "states": [
            ("awaiting_payment", "Ожидание\nдепозита"),
            ("compliance_review", "Проверка\nкомплаенса"),
            ("approved", "Одобрена"),
            ("funds_confirmed", "Средства\nподтверждены"),
            ("payout_pending", "Выплата\nв процессе"),
            ("paid", "Оплачена"),
            ("reconciliation_pending", "Ожидание\nсверки"),
            ("completed", "Завершена"),
        ],
        "rejected": "Отклонена",
        "cancelled": "Отменена",
        "payout_failed": "Ошибка\nвыплаты",
        "rec_exc": "Исключение\nсверки",
        "initial": "Начальное состояние",
        "note": "Недопустимые переходы отклоняются RemittanceStateMachine (доменный код).",
        "expiry": "истечение окна оплаты",
        "retry": "повтор",
    },
}


def diagram_lifecycle(lang="es"):
    L = LC[lang]
    fig, ax = _canvas(15.5, 6.2)

    bw, bh = 0.100, 0.145
    xs = [0.030 + i * 0.1225 for i in range(8)]
    y_main = 0.72

    def state(x, y, label, fill=LIGHT, edge=BLUE, color=NAVY, w=bw, h=bh):
        ax.add_patch(FancyBboxPatch((x, y), w, h,
                                    boxstyle="round,pad=0.003,rounding_size=0.022",
                                    linewidth=1.1, edgecolor=edge, facecolor=fill, zorder=2))
        ax.text(x + w / 2, y + h / 2, label, ha="center", va="center", fontsize=6.9,
                color=color, fontweight="bold", zorder=3, linespacing=1.2)

    for i, (code, label) in enumerate(L["states"]):
        fill = "#E2F6EE" if code == "completed" else LIGHT
        edge = GREEN if code == "completed" else BLUE
        state(xs[i], y_main, label, fill=fill, edge=edge)

    for i in range(7):
        _arrow(ax, (xs[i] + bw, y_main + bh / 2), (xs[i + 1], y_main + bh / 2), color=BLUE, lw=1.2)

    ax.add_patch(plt.Circle((0.012, y_main + bh / 2), 0.008, color=NAVY, zorder=3))
    _arrow(ax, (0.020, y_main + bh / 2), (xs[0], y_main + bh / 2), color=NAVY, lw=1.2)
    ax.text(0.012, y_main - 0.028, L["initial"], ha="left", va="top", fontsize=6.4,
            color=GRAY, style="italic")

    y_alt = 0.26
    state(xs[1], y_alt, L["rejected"], fill="#FFEFEB", edge=RED, color="#8A1F16")
    state(0.315, y_alt, L["cancelled"], fill="#FFEFEB", edge=RED, color="#8A1F16")
    state(xs[4], y_alt, L["payout_failed"], fill="#FBF0DA", edge=AMBER, color="#7A4A00")
    state(xs[6], y_alt, L["rec_exc"], fill="#FBF0DA", edge=AMBER, color="#7A4A00",
          w=0.108, h=0.135)

    _arrow(ax, (xs[1] + bw / 2, y_main), (xs[1] + bw / 2, y_alt + bh), color=RED, lw=1.0)
    _arrow(ax, (xs[0] + bw / 2, y_main), (0.315 + bw / 2, y_alt + bh), color=RED, lw=1.0,
           rad=0.08, label=L["expiry"], label_offset=(0.0, 0.055))
    _arrow(ax, (xs[4] + bw / 2, y_main), (xs[4] + bw / 2, y_alt + bh), color=AMBER, lw=1.0)
    _arrow(ax, (xs[6] + bw / 2, y_main), (xs[6] + bw / 2, y_alt + 0.135), color=AMBER, lw=1.0)

    _arrow(ax, (xs[4] + bw, y_alt + bh / 2), (xs[4] + bw + 0.030, y_main - 0.010),
           color=AMBER, lw=0.9, rad=-0.55, dashed=True, label=L["retry"],
           label_offset=(0.036, -0.02))
    _arrow(ax, (xs[6] + 0.104, y_alt + 0.068), (xs[6] + bw, y_main), color=AMBER,
           lw=0.9, rad=0.45, dashed=True)

    ax.text(0.5, 0.055, L["note"], ha="center", va="center", fontsize=6.8, color=GRAY, style="italic")
    return _save(fig, f"lifecycle_{lang}.png")


# ---------------------------------------------------------------------------
# 3. ER conceptual
# ---------------------------------------------------------------------------
ER = {
    "es": {
        "titles": {
            "countries": "countries — países", "currencies": "currencies — monedas",
            "users": "users — usuarios", "beneficiaries": "beneficiaries — beneficiarios",
            "remittances": "remittances — remesas", "quotes": "remittance_quotes — cotizaciones",
            "deposits": "deposit_requests — depósitos", "compliance": "compliance_checks — controles",
            "payouts": "payout_orders — pagos",
        },
    },
    "ru": {
        "titles": {
            "countries": "countries — страны", "currencies": "currencies — валюты",
            "users": "users — пользователи", "beneficiaries": "beneficiaries — получатели",
            "remittances": "remittances — переводы", "quotes": "remittance_quotes — расчёты",
            "deposits": "deposit_requests — депозиты", "compliance": "compliance_checks — проверки",
            "payouts": "payout_orders — выплаты",
        },
    },
}

ER_ATTRS = {
    "countries": ["id  PK", "iso2 / iso3  UQ", "name"],
    "currencies": ["code  PK", "name", "minor_units"],
    "users": ["id  PK", "public_id  UQ", "email  UQ", "status"],
    "beneficiaries": ["id  PK", "sender_user_id  FK", "country_id  FK", "status"],
    "remittances": ["id  PK", "reference  UQ", "sender_user_id  FK", "beneficiary_id  FK", "status"],
    "quotes": ["id  PK", "user_id  FK", "exchange_rate", "expires_at"],
    "deposits": ["id  PK", "remittance_id  FK", "payment_reference  UQ", "status"],
    "compliance": ["id  PK", "remittance_id  FK", "check_type", "risk_score"],
    "payouts": ["id  PK", "remittance_id  FK", "provider_reference", "status"],
}


def diagram_er_conceptual(lang="es"):
    L = ER[lang]
    fig, ax = _canvas(14.4, 9.0)
    w, h = 0.215, 0.195

    pos = {
        "countries": (0.020, 0.760),
        "users": (0.020, 0.420),
        "currencies": (0.020, 0.080),
        "beneficiaries": (0.300, 0.620),
        "quotes": (0.300, 0.110),
        "remittances": (0.545, 0.360),
        "deposits": (0.795, 0.760),
        "compliance": (0.795, 0.445),
        "payouts": (0.795, 0.120),
    }

    for key, (x, y) in pos.items():
        fill = "#DCEBFF" if key == "remittances" else LIGHTER
        edge = NAVY if key == "remittances" else BLUE
        _box(ax, x, y, w, h, L["titles"][key], ER_ATTRS[key],
             fill=fill, edge=edge, fs_title=7.1, fs_body=6.2, line_step=0.0265, pad_top=0.058)

    def side(key, which):
        x, y = pos[key]
        return {
            "right": (x + w, y + h / 2), "left": (x, y + h / 2),
            "top": (x + w / 2, y + h), "bottom": (x + w / 2, y),
        }[which]

    _arrow(ax, side("countries", "right"), (pos["users"][0] + w / 2, pos["users"][1] + h),
           label="1:N", rad=-0.25)
    _arrow(ax, side("currencies", "top"), (pos["quotes"][0] + w / 2, pos["quotes"][1]),
           label="1:N", rad=0.0, dashed=True)
    _arrow(ax, side("users", "right"), (pos["beneficiaries"][0], pos["beneficiaries"][1] + 0.05),
           label="1:N", rad=-0.2)
    _arrow(ax, side("beneficiaries", "right"), (pos["remittances"][0], pos["remittances"][1] + 0.10),
           label="1:N", rad=-0.2)
    _arrow(ax, (pos["quotes"][0] + w - 0.02, pos["quotes"][1] + h),
           (pos["remittances"][0] + 0.02, pos["remittances"][1]), label="1:N", rad=-0.2)
    _arrow(ax, side("remittances", "right"), (pos["deposits"][0], pos["deposits"][1] + 0.05),
           label="1:N", rad=0.0, fs=5.8)
    _arrow(ax, side("remittances", "right"), (pos["compliance"][0], pos["compliance"][1] + 0.08),
           label="1:N", rad=0.0, fs=5.8)
    _arrow(ax, side("remittances", "right"), (pos["payouts"][0], pos["payouts"][1] + 0.10),
           label="1:N", rad=0.0, fs=5.8)

    return _save(fig, f"er_conceptual_{lang}.png")


# ---------------------------------------------------------------------------
# 4. Arquitectura
# ---------------------------------------------------------------------------
ARCH = {
    "es": {
        "bands": ["Presentación", "Borde / red", "Aplicación", "Datos y almacenamiento", "Procesos programados"],
        "external": "Servicios externos",
        "boxes": {
            "spa": ("SPA React + Vite", ["Temas, idioma y formularios", "Consumo de API REST"]),
            "pages": ("GitHub Pages + CDN", ["Distribución estática", "HTTPS gestionado"]),
            "caddy": ("Caddy 2", ["TLS automático", "Proxy inverso a :8080"]),
            "api": ("API REST Yii2 / PHP 8.3", ["Controladores y rutas", "Dominio y máquina de estados", "Seguridad y RBAC"]),
            "worker1": ("rate-updater", ["php yii rates/update", "Cada 6 horas"]),
            "worker2": ("remittances/expire", ["Cancelación por ventana", "Cada 10 minutos"]),
            "pg": ("PostgreSQL 17", ["Esquema relacional", "Volumen persistente"]),
            "redis": ("Redis", ["Caché y sesiones", "Límites de tasa"]),
            "vault": ("Almacén privado", ["KYC cifrado", "Claves y secretos"]),
            "sber": ("СБП C2P sandbox", "QR persona a persona"),
            "enzona": ("EnZona sandbox", "QR Cuba"),
            "rates": ("BCC / CBR", "Tasas oficiales"),
            "mail": ("SMTP / Brevo", "Correo transaccional"),
        },
    },
    "ru": {
        "bands": ["Представление", "Периметр / сеть", "Приложение", "Данные и хранение", "Плановые процессы"],
        "external": "Внешние сервисы",
        "boxes": {
            "spa": ("SPA React + Vite", ["Темы, язык и формы", "Потребление REST API"]),
            "pages": ("GitHub Pages + CDN", ["Статическая раздача", "Управляемый HTTPS"]),
            "caddy": ("Caddy 2", ["Автоматический TLS", "Обратный прокси на :8080"]),
            "api": ("REST API Yii2 / PHP 8.3", ["Контроллеры и маршруты", "Домен и машина состояний", "Безопасность и RBAC"]),
            "worker1": ("rate-updater", ["php yii rates/update", "Каждые 6 часов"]),
            "worker2": ("remittances/expire", ["Отмена по окну оплаты", "Каждые 10 минут"]),
            "pg": ("PostgreSQL 17", ["Реляционная схема", "Постоянный том"]),
            "redis": ("Redis", ["Кэш и сессии", "Ограничение частоты"]),
            "vault": ("Приватное хранилище", ["KYC зашифрован", "Ключи и секреты"]),
            "sber": ("СБП C2P sandbox", "QR от человека к человеку"),
            "enzona": ("EnZona sandbox", "QR Куба"),
            "rates": ("БЦК / ЦБ РФ", "Официальные курсы"),
            "mail": ("SMTP / Brevo", "Транзакционная почта"),
        },
    },
}


def diagram_architecture(lang="es"):
    L = ARCH[lang]
    fig, ax = _canvas(15.0, 9.2)

    bands_y = [0.815, 0.635, 0.455, 0.275, 0.095]
    bh = 0.155

    for label, by in zip(L["bands"], bands_y):
        ax.add_patch(FancyBboxPatch((0.130, by - 0.010), 0.590, bh + 0.020,
                                    boxstyle="round,pad=0.002,rounding_size=0.010",
                                    linewidth=0.8, edgecolor=BORDER, facecolor="#FBFCFE", zorder=0))
        ax.text(0.062, by + bh / 2, label, ha="center", va="center", fontsize=6.6,
                color=BLUE, fontweight="bold", rotation=90)

    def put(key, x, y, w, h=bh, fill=LIGHTER, edge=BLUE):
        title, lines = L["boxes"][key]
        if isinstance(lines, str):
            lines = [lines]
        _box(ax, x, y, w, h, title, lines, fill=fill, edge=edge, fs_title=7.5, fs_body=6.3)

    # Presentación
    put("spa", 0.145, bands_y[0], 0.300)
    put("pages", 0.470, bands_y[0], 0.235)
    # Borde
    put("caddy", 0.145, bands_y[1], 0.250)
    # Aplicación
    put("api", 0.145, bands_y[2], 0.400, fill="#DCEBFF", edge=NAVY)
    # Procesos programados (banda inferior) y datos
    put("pg", 0.145, bands_y[3], 0.175)
    put("redis", 0.345, bands_y[3], 0.150)
    put("vault", 0.520, bands_y[3], 0.185)
    put("worker1", 0.145, bands_y[4], 0.255)
    put("worker2", 0.435, bands_y[4], 0.255)

    # Servicios externos (columna derecha)
    ax.add_patch(FancyBboxPatch((0.745, 0.085), 0.245, 0.885,
                                boxstyle="round,pad=0.004,rounding_size=0.016",
                                linewidth=1.1, edgecolor=VIOLET, facecolor="#F8F6FE", zorder=0))
    ax.text(0.8675, 0.952, L["external"], ha="center", va="center", fontsize=7.8,
            color=VIOLET, fontweight="bold")

    ext = [("sber", 0.760), ("enzona", 0.595), ("rates", 0.430), ("mail", 0.265)]
    for key, ey in ext:
        put(key, 0.760, ey, 0.215, h=0.125, fill="#F1EDFC", edge=VIOLET)

    # Conectores
    _arrow(ax, (0.400, bands_y[0] + 0.05), (0.270, bands_y[1] + bh), label="HTTPS", rad=-0.2, fs=6.0)
    _arrow(ax, (0.470, bands_y[0] + 0.10), (0.400, bands_y[0] + 0.10), style="<|-|>",
           label="artefactos", rad=0.0, fs=5.8, dashed=True)
    _arrow(ax, (0.270, bands_y[1]), (0.270, bands_y[2] + bh), label="TLS / JSON", rad=0.0, fs=6.0)
    _arrow(ax, (0.225, bands_y[2]), (0.225, bands_y[3] + bh), label="SQL", rad=0.0, fs=6.0,
           label_offset=(0.048, 0.0))
    _arrow(ax, (0.420, bands_y[2]), (0.420, bands_y[3] + bh), label="caché", rad=0.0, fs=6.0,
           label_offset=(0.040, 0.0))
    _arrow(ax, (0.580, bands_y[2]), (0.610, bands_y[3] + bh), label="", rad=0.0, fs=6.0,
           dashed=True)
    _arrow(ax, (0.275, bands_y[4] + bh), (0.275, bands_y[3]), label="cron", rad=0.0, fs=5.8,
           dashed=True, label_offset=(0.032, 0.0))
    _arrow(ax, (0.470, bands_y[4] + bh), (0.335, bands_y[3]), label="", rad=0.0, fs=6.0,
           dashed=True)
    _arrow(ax, (0.545, bands_y[2] + bh / 2), (0.755, bands_y[2] + bh / 2),
           label="webhooks / API", rad=0.0, fs=6.0, dashed=True)

    return _save(fig, f"architecture_{lang}.png")


# ---------------------------------------------------------------------------
# 5. ETL
# ---------------------------------------------------------------------------
ETL = {
    "es": {
        "stages": [
            ("Extracción", ["BCC (tasa oficial)", "CBR (respaldo)", "Webhook СБП / EnZona",
                            "Carga manual del administrador"]),
            ("Transformación", ["Validación de tipos", "Normalización ISO-4217", "Deduplicación por clave",
                                "Cálculo de comisión y total"]),
            ("Carga", ["exchange_rates", "bank_transactions", "deposit_requests",
                       "remittance_state_events"]),
            ("Post-proceso", ["Conciliación", "Transición de estado", "Notificación in-app + e-mail",
                              "Registro de auditoría"]),
        ],
        "source": "Fuentes de datos",
        "target": "Destino persistente",
        "batch": "Carga por lotes (migraciones y semillas)",
        "stream": "Carga incremental (webhook / cron)",
    },
    "ru": {
        "stages": [
            ("Извлечение", ["БЦК (официальный курс)", "ЦБ РФ (резерв)", "Webhook СБП / EnZona",
                            "Ручной ввод администратора"]),
            ("Преобразование", ["Проверка типов", "Нормализация ISO-4217", "Дедупликация по ключу",
                                "Расчёт комиссии и итога"]),
            ("Загрузка", ["exchange_rates", "bank_transactions", "deposit_requests",
                          "remittance_state_events"]),
            ("Постобработка", ["Сверка", "Смена состояния", "Уведомление in-app + e-mail",
                               "Запись аудита"]),
        ],
        "source": "Источники данных",
        "target": "Целевое хранилище",
        "batch": "Пакетная загрузка (миграции и сиды)",
        "stream": "Инкрементальная загрузка (webhook / cron)",
    },
}


def diagram_etl(lang="es"):
    L = ETL[lang]
    fig, ax = _canvas(14.5, 4.9)

    colors = ["#EAF3FF", "#E8F7F1", "#FFF4E2", "#F3EFFF"]
    edges = [BLUE, GREEN, AMBER, VIOLET]
    w, h = 0.215, 0.215
    xs = [0.020, 0.262, 0.504, 0.746]
    y = 0.300

    for i, ((title, lines), x) in enumerate(zip(L["stages"], xs)):
        _box(ax, x, y, w, h, title, lines, fill=colors[i], edge=edges[i],
             fs_title=8.4, fs_body=6.7, pad_top=0.058, line_step=0.0285)
        if i < 3:
            _arrow(ax, (x + w, y + h / 2), (xs[i + 1], y + h / 2), color=GRAY, lw=1.3)

    ax.text(0.020, 0.585, L["source"], ha="left", fontsize=7.4, color=GRAY, fontweight="bold")
    ax.text(0.760, 0.585, L["target"], ha="left", fontsize=7.4, color=GRAY, fontweight="bold")
    ax.text(0.020, 0.205, L["batch"], ha="left", fontsize=7.0, color=BLUE)
    ax.text(0.504, 0.205, L["stream"], ha="left", fontsize=7.0, color=GREEN)

    return _save(fig, f"etl_{lang}.png")



# ---------------------------------------------------------------------------
# 5.1 ER lógico (ERWin Logical)
# ---------------------------------------------------------------------------
ER_LOGICAL = {
    "es": {
        "title": "Modelo lógico — relaciones principales, PK/FK",
        "groups": ["Identidad", "Operación", "Tesorería", "Control/Soporte"],
    },
    "ru": {
        "title": "Логическая модель — основные отношения, PK/FK",
        "groups": ["Идентификация", "Операции", "Казначейство", "Контроль/Поддержка"],
    },
}

ERL_TABLES = {
    "users": ("users", ["id PK", "public_id UQ", "email UQ", "role, status", "country_id FK"]),
    "profiles": ("user_profiles", ["user_id PK,FK", "first_name", "last_name", "residence_country_id FK"]),
    "beneficiaries": ("beneficiaries", ["id PK", "sender_user_id FK", "country_id FK", "payout_method_code"]),
    "quotes": ("remittance_quotes", ["id PK", "user_id FK", "send/receive amount", "exchange_rate", "expires_at"]),
    "remittances": ("remittances", ["id PK", "reference UQ", "sender_user_id FK", "beneficiary_id FK", "quote_id FK", "status"]),
    "deposits": ("deposit_requests", ["id PK", "remittance_id FK", "bank_connection_id FK", "payment_reference UQ", "status"]),
    "payouts": ("payout_orders", ["id PK", "remittance_id FK", "beneficiary_id FK", "amount, currency FK", "status"]),
    "bank": ("bank_transactions", ["id PK", "bank_connection_id FK", "provider_tx_id", "amount, currency FK", "status"]),
    "recon": ("reconciliation_cases", ["id PK", "bank_transaction_id FK", "deposit_request_id FK", "remittance_id FK"]),
    "kyc": ("kyc_cases", ["id PK", "user_id FK", "status", "reviewed_by_user_id FK"]),
    "audit": ("audit_logs", ["id PK", "actor_user_id FK", "action", "entity_type/id", "created_at"]),
}


def diagram_er_logical(lang="es"):
    L = ER_LOGICAL[lang]
    fig, ax = _canvas(14.8, 8.6)
    ax.text(0.5, 0.975, L["title"], ha="center", va="top", fontsize=11, fontweight="bold", color=NAVY)
    # group bands
    bands = [(0.01, 0.02, 0.31, 0.92, L["groups"][0], "#EEF5FF"), (0.33, 0.02, 0.34, 0.92, L["groups"][1], "#F4FAF7"),
             (0.68, 0.52, 0.31, 0.42, L["groups"][2], "#FFF8EE"), (0.68, 0.02, 0.31, 0.48, L["groups"][3], "#F7F3FF")]
    for x, y, w, h, title, fill in bands:
        ax.add_patch(FancyBboxPatch((x, y), w, h, boxstyle="round,pad=0.004,rounding_size=0.012", linewidth=0.8, edgecolor=BORDER, facecolor=fill, zorder=0))
        ax.text(x + 0.01, y + h - 0.015, title, fontsize=8.2, fontweight="bold", color=BLUE, va="top")
    # positions
    pos = {
        "users": (0.03, 0.70, 0.27, 0.17), "profiles": (0.03, 0.47, 0.27, 0.15), "beneficiaries": (0.03, 0.22, 0.27, 0.15),
        "quotes": (0.35, 0.72, 0.30, 0.17), "remittances": (0.35, 0.42, 0.30, 0.22), "deposits": (0.35, 0.16, 0.30, 0.17),
        "payouts": (0.70, 0.72, 0.27, 0.16), "bank": (0.70, 0.54, 0.27, 0.14),
        "recon": (0.70, 0.30, 0.27, 0.14), "kyc": (0.70, 0.14, 0.27, 0.12), "audit": (0.70, 0.02, 0.27, 0.10)
    }
    # adjust audit inside control band
    pos["audit"] = (0.70, 0.04, 0.27, 0.09)
    pos["kyc"] = (0.70, 0.15, 0.27, 0.13)
    pos["recon"] = (0.70, 0.31, 0.27, 0.15)
    for k, (x, y, w, h) in pos.items():
        t, lines = ERL_TABLES[k]
        edge = NAVY if k == "remittances" else BLUE
        fill2 = "#DCEBFF" if k == "remittances" else "white"
        _box(ax, x, y, w, h, t, lines, fill=fill2, edge=edge, fs_title=7.2, fs_body=5.8, line_step=0.022, pad_top=0.050)
    def R(k, side):
        x,y,w,h=pos[k]
        return {"r":(x+w,y+h/2),"l":(x,y+h/2),"t":(x+w/2,y+h),"b":(x+w/2,y)}[side]
    _arrow(ax, R("users","b"), R("profiles","t"), label="1:1")
    _arrow(ax, R("users","b"), R("beneficiaries","t"), label="1:N", rad=-0.15)
    _arrow(ax, R("users","r"), R("quotes","l"), label="1:N")
    _arrow(ax, R("users","r"), R("remittances","l"), label="1:N", rad=0.1)
    _arrow(ax, R("beneficiaries","r"), R("remittances","l"), label="1:N", rad=-0.15)
    _arrow(ax, R("quotes","b"), R("remittances","t"), label="1:0..1")
    _arrow(ax, R("remittances","r"), R("deposits","l"), label="1:N", rad=0.15)
    _arrow(ax, R("remittances","r"), R("payouts","l"), label="1:N", rad=-0.15)
    _arrow(ax, R("deposits","r"), R("recon","l"), label="1:0..N", rad=0.1)
    _arrow(ax, R("bank","b"), R("recon","t"), label="1:0..N")
    _arrow(ax, R("users","r"), R("kyc","l"), label="1:N", rad=-0.25)
    _arrow(ax, R("users","r"), R("audit","l"), label="1:N", rad=-0.35)
    return _save(fig, f"er_logical_{lang}.png")


# ---------------------------------------------------------------------------
# 5.2 ER físico (ERWin Physical)
# ---------------------------------------------------------------------------
PHYS = {
    "es": {"title": "Modelo físico — tipos, nulabilidad y restricciones (núcleo)"},
    "ru": {"title": "Физическая модель — типы, NULL и ограничения (ядро)"},
}

PHYS_TABLES = [
    ("users", ["id BIGSERIAL PK", "public_id CHAR(36) UQ NN", "email VARCHAR(190) UQ", "password_hash VARCHAR(255) NN", "role VARCHAR(20) NN", "status VARCHAR(20) NN", "country_id SMALLINT FK", "created_at TIMESTAMP NN"], "#EEF5FF", BLUE),
    ("remittances", ["id BIGSERIAL PK", "reference VARCHAR(40) UQ NN", "sender_user_id BIGINT FK NN", "beneficiary_id BIGINT FK NN", "quote_id BIGINT FK", "send_amount DECIMAL(20,2) NN", "exchange_rate DECIMAL(20,10) NN", "status VARCHAR(25) NN", "created_at TIMESTAMP NN"], "#DCEBFF", NAVY),
    ("deposit_requests", ["id BIGSERIAL PK", "remittance_id BIGINT FK NN", "bank_connection_id BIGINT FK NN", "expected_amount DECIMAL(20,2) NN", "payment_reference VARCHAR(80) UQ", "status VARCHAR(25) NN", "matched_tx_id BIGINT FK", "confirmed_at TIMESTAMP"], "#FFF8EE", AMBER),
    ("bank_transactions", ["id BIGSERIAL PK", "bank_connection_id BIGINT FK NN", "provider_tx_id VARCHAR(120)", "amount DECIMAL(20,2) NN", "currency_code CHAR(3) FK NN", "value_date DATE", "provider_status VARCHAR(40)"], "#F4FAF7", GREEN),
    ("notifications", ["id BIGSERIAL PK", "public_id CHAR(36) UQ NN", "user_id BIGINT FK NN", "type VARCHAR(64) NN", "title VARCHAR(190) NN", "is_read BOOLEAN NN", "created_at TIMESTAMP NN"], "#F7F3FF", VIOLET),
    ("remittance_state_events", ["id BIGSERIAL PK", "remittance_id BIGINT FK NN", "from_status VARCHAR(25)", "to_status VARCHAR(25) NN", "actor_user_id BIGINT FK", "reason VARCHAR(500) NN", "created_at TIMESTAMP NN"], "#F7F3FF", VIOLET),
]


def diagram_er_physical(lang="es"):
    L = PHYS[lang]
    fig, ax = _canvas(14.8, 8.8)
    ax.text(0.5, 0.975, L["title"], ha="center", va="top", fontsize=11, fontweight="bold", color=NAVY)
    coords = [(0.02,0.53,0.31,0.39),(0.35,0.48,0.31,0.44),(0.68,0.53,0.30,0.39),(0.02,0.07,0.31,0.38),(0.35,0.07,0.31,0.33),(0.68,0.07,0.30,0.38)]
    for (name, cols, fill, edge), (x,y,w,h) in zip(PHYS_TABLES, coords):
        _box(ax, x, y, w, h, name, cols, fill=fill, edge=edge, fs_title=7.6, fs_body=5.7, line_step=0.022, pad_top=0.050)
    # arrows
    def C(i, side):
        x,y,w,h=coords[i]; return {"r":(x+w,y+h/2),"l":(x,y+h/2),"t":(x+w/2,y+h),"b":(x+w/2,y)}[side]
    _arrow(ax, C(0,"r"), C(1,"l"), label="FK sender", rad=0.05)
    _arrow(ax, C(1,"r"), C(2,"l"), label="FK remittance", rad=0.0)
    _arrow(ax, C(3,"r"), C(2,"b"), label="FK matched_tx", rad=-0.15)
    _arrow(ax, C(1,"b"), C(4,"t"), label="eventos/notif", rad=0.2, dashed=True)
    _arrow(ax, C(1,"r"), C(5,"l"), label="FK remittance", rad=-0.2)
    ax.text(0.5, 0.015, "NN=NOT NULL  UQ=UNIQUE  FK=FOREIGN KEY  PK=PRIMARY KEY", ha="center", fontsize=7, color=GRAY)
    return _save(fig, f"er_physical_{lang}.png")


# ---------------------------------------------------------------------------
# 5.3 Esquema relacional
# ---------------------------------------------------------------------------
REL = {
    "es": {"title": "Esquema relacional — dominios y relaciones clave"},
    "ru": {"title": "Реляционная схема — домены и ключевые связи"},
}

REL_GROUPS = {
    "es": [
        ("Maestros", ["countries", "currencies", "payment_methods", "platform_settings", "funding_payment_methods"]),
        ("Identidad", ["users", "user_profiles", "user_consents", "auth_challenges", "email/password tokens"]),
        ("Operación", ["beneficiaries", "remittance_quotes", "remittances", "remittance_state_events", "deposit_requests"]),
        ("Tesorería/Banco", ["bank_connections", "bank_transactions", "bank_webhook_events", "payout_orders", "payout_attempts"]),
        ("Control/Contabilidad", ["compliance_checks", "reconciliation_cases", "wallets", "wallet_ledger_entries", "ledger_*"]),
        ("Soporte", ["notifications", "kyc_cases", "kyc_documents", "exchange_rates", "audit_logs", "idempotency_keys", "outbox_messages"]),
    ],
    "ru": [
        ("Справочники", ["countries", "currencies", "payment_methods", "platform_settings", "funding_payment_methods"]),
        ("Идентификация", ["users", "user_profiles", "user_consents", "auth_challenges", "email/password tokens"]),
        ("Операции", ["beneficiaries", "remittance_quotes", "remittances", "remittance_state_events", "deposit_requests"]),
        ("Казначейство/Банк", ["bank_connections", "bank_transactions", "bank_webhook_events", "payout_orders", "payout_attempts"]),
        ("Контроль/Учёт", ["compliance_checks", "reconciliation_cases", "wallets", "wallet_ledger_entries", "ledger_*"]),
        ("Поддержка", ["notifications", "kyc_cases", "kyc_documents", "exchange_rates", "audit_logs", "idempotency_keys", "outbox_messages"]),
    ],
}


def diagram_schema_relational(lang="es"):
    L = REL[lang]
    groups = REL_GROUPS[lang]
    fig, ax = _canvas(14.8, 8.4)
    ax.text(0.5, 0.975, L["title"], ha="center", va="top", fontsize=11, fontweight="bold", color=NAVY)
    colors = [LIGHT, "#EEF7F2", "#FFF8EE", "#F3F7FF", "#F7F3FF", "#FFF1F3"]
    edges = [BLUE, GREEN, AMBER, "#2A7ABF", VIOLET, RED]
    cols = 3
    bw, bh, gapx, gapy = 0.31, 0.38, 0.02, 0.03
    start_x, start_y = 0.02, 0.54
    for i, (gtitle, items) in enumerate(groups):
        r = i // cols
        c = i % cols
        x = start_x + c * (bw + gapx)
        y = start_y - r * (bh + gapy)
        lines = ["• " + it for it in items]
        _box(ax, x, y, bw, bh, gtitle, lines, fill=colors[i], edge=edges[i], fs_title=8.0, fs_body=6.3, line_step=0.026, pad_top=0.060)
    # arrows between domains
    # remittances links
    ax.annotate("", xy=(0.33, 0.73), xytext=(0.33, 0.73),)
    _arrow(ax, (0.18,0.54), (0.18,0.50), label="FK", fs=5.5, color=GRAY)
    _arrow(ax, (0.33,0.35), (0.35,0.35), label="FK", fs=5.5, color=GRAY)
    _arrow(ax, (0.66,0.35), (0.68,0.35), label="FK", fs=5.5, color=GRAY)
    _arrow(ax, (0.49,0.54), (0.49,0.50), label="eventos", fs=5.5, color=GRAY)
    _arrow(ax, (0.64,0.73), (0.66,0.73), label="ref", fs=5.5, color=GRAY)
    ax.text(0.5, 0.015, "PK/FK declaradas · integridad referencial · dominios alineados a migraciones Yii2", ha="center", fontsize=7, color=GRAY)
    return _save(fig, f"schema_relational_{lang}.png")


def build_all(lang="es"):
    return [
        diagram_use_cases(lang),
        diagram_lifecycle(lang),
        diagram_er_conceptual(lang),
        diagram_er_logical(lang),
        diagram_er_physical(lang),
        diagram_schema_relational(lang),
        diagram_architecture(lang),
        diagram_etl(lang),
    ]


if __name__ == "__main__":
    for language in ("es", "ru"):
        for path in build_all(language):
            print("ok", path)

