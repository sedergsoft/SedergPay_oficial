# -*- coding: utf-8 -*-
"""Contenido del informe académico — español, capítulos 1 y 2."""
from __future__ import annotations

from blocks import bul, call, code, h1, h2, h3, img, kpi, lead, note, num, p, spacer, tbl

LANG = "es"

BLOCKS = []
B = BLOCKS.extend


# ===========================================================================
# CAPÍTULO 1 — VISIÓN GENERAL DEL SISTEMA
# ===========================================================================
B([
    h1("1. VISIÓN GENERAL DEL SISTEMA"),
    p(
        "El presente capítulo establece el marco de referencia del sistema SEDERG_PAY: "
        "el encargo recibido, su finalidad, las capacidades funcionales efectivamente "
        "disponibles, la delimitación del dominio, los usuarios, las políticas de "
        "retención, los eventos que modifican el estado y el modelo de ciclo de vida. "
        "La exposición distingue de manera explícita entre lo implementado y verificado "
        "en el entorno de ejecución, lo implementado en modo sandbox y lo diferido a "
        "etapas posteriores, conforme a la práctica de transparencia técnica adoptada "
        "por el proyecto."
    ),
    kpi([
        ("39", "tablas en producción"),
        ("12", "estados de la remesa"),
        ("6 h", "ventana de pago"),
        ("3 %", "comisión configurada"),
    ]),
])

# ---------------------------------------------------------------- 1.1
B([
    h2("1.1. Formulación del encargo"),
    p(
        "El encargo consiste en diseñar, construir y documentar una plataforma de "
        "remesas transfronterizas entre la Federación de Rusia y la República de Cuba, "
        "con operación en ambos sentidos, que permita a un usuario registrado cotizar "
        "un tipo de cambio, crear una orden de remesa, generar una orden de pago para "
        "el fondeo y realizar el seguimiento del ciclo completo hasta su conciliación. "
        "El sistema debe operar sobre rails bancarios reales en la medida en que estos "
        "se encuentren contractualmente disponibles y, mientras ello no ocurra, sobre "
        "un entorno sandbox explícitamente señalizado."
    ),
    lead("Alcance contractual del encargo"),
    bul(
        "Plataforma web responsiva con backend de API REST, base de datos relacional y "
        "procesos programados de actualización y expiración.",
        "Corredores Rusia → Cuba y Cuba → Rusia, con rublo ruso (RUB) y peso cubano "
        "(CUP) como monedas operativas, y USD/EUR como monedas de catálogo.",
        "Fondeo mediante СБП (Sistema de Pagos Rápido del Banco de Rusia) en su "
        "modalidad persona a persona (C2P) con código QR, exclusivamente en RUB y en "
        "modo sandbox para el banco Sberbank.",
        "Gestión de beneficiarios, controles de cumplimiento (KYC/AML), conciliación "
        "de depósitos, registro contable de doble partida y auditoría.",
        "Notificaciones en la aplicación y por correo electrónico para cada evento "
        "relevante para el usuario.",
        "Panel administrativo para tasas, métodos de fondeo, usuarios, KYC, ajustes de "
        "plataforma y reportes.",
        "Documentación técnica, runbooks operativos y evidencia de verificación."
    ),
    lead("Fases de ejecución y estado"),
    tbl(
        ["Fase", "Contenido", "Entregable principal", "Estado"],
        [
            ["F1", "Análisis, modelo físico y migraciones", "Esquema PostgreSQL y diccionario de datos", "Completada"],
            ["F2", "Núcleo transaccional", "Cotización, remesa, depósito y estados", "Completada"],
            ["F3", "Fondeo СБП C2P y QR", "Método ru_sbp_c2p en sandbox", "Completada (sandbox)"],
            ["F4", "Cumplimiento, KYC y endurecimiento", "Flujo KYC, ClamAV, cifrado, RBAC", "Completada"],
            ["F5", "Notificaciones", "In-app + correo transaccional", "Completada"],
            ["F6", "Experiencia de usuario", "Temas, i18n, cabecera móvil, SEO", "Completada"],
            ["F7", "Producción plena y OIDC", "Federación de identidad y cutover", "Diferida"],
        ],
        widths=[1.0, 5.0, 6.4, 3.2],
        font=8.4,
        center=(0,),
    ),
    call(
        "Decisión vigente sobre autenticación en producción",
        "El entorno de producción mantiene SEDERG_AUTH_MODE=development, "
        "SEDERG_ALLOW_DEV_HEADER_AUTH=1 y SEDERG_EXPOSE_AUTH_STATE=1. La migración a "
        "OpenID Connect (OIDC) con un proveedor corporativo se ha diferido por decisión "
        "del patrocinador y no forma parte del alcance cerrado de esta entrega. El "
        "sistema se encuentra, por tanto, en producción controlada y no en producción "
        "abierta al público general.",
    ),
    lead("Criterios de aceptación"),
    tbl(
        ["Criterio", "Umbral de aceptación", "Verificación"],
        [
            ["Corredor RU→CU operable", "Cotización, remesa y orden de pago generadas de extremo a extremo", "Prueba funcional registrada"],
            ["Corredor CU→RU operable", "Flujo inverso con moneda CUP", "Prueba funcional registrada"],
            ["Ventana de pago", "Cancelación automática a las 6 h configurables", "Job y comprobación perezosa"],
            ["Unicidad de orden de pago", "Segunda solicitud devuelve 409 con referencia existente", "Prueba de API"],
            ["Notificación completa", "Fila in-app y correo por cada evento", "Log de correo y consulta SQL"],
            ["Disponibilidad de API", "Healthcheck 200 en el dominio de producción", "Monitorización externa"],
        ],
        widths=[4.4, 8.0, 4.1],
        font=8.4,
    ),
])

# ---------------------------------------------------------------- 1.2
B([
    h2("1.2. Finalidad y objetivos de la creación del sistema"),
    p(
        "SEDERG_PAY tiene por finalidad sustituir un proceso de remesas articulado sobre "
        "acuerdos informales, hojas de cálculo y confirmaciones manuales por una "
        "plataforma trazable, auditable y susceptible de supervisión. El sistema "
        "persigue que cada importe remitido pueda reconstruirse íntegramente —quién lo "
        "envió, a quién, con qué tasa, con qué comisión, en qué cuenta se recibió, qué "
        "control de cumplimiento se aplicó y qué asiento contable se generó— sin "
        "depender de la memoria del operador."
    ),
    lead("Objetivo general"),
    p(
        "Disponer de una plataforma de remesas Rusia–Cuba que garantice integridad "
        "financiera, trazabilidad extremo a extremo, cumplimiento normativo verificable "
        "y una experiencia de usuario equiparable a la de los operadores internacionales "
        "del sector."
    ),
    lead("Objetivos específicos"),
    tbl(
        ["N.º", "Objetivo específico", "Indicador de logro"],
        [
            ["O1", "Modelar el dominio financiero con precisión decimal absoluta", "Importes en DECIMAL(20,2); ausencia de coma flotante"],
            ["O2", "Automatizar el ciclo de vida de la remesa", "Máquina de estados con 12 estados y transiciones validadas"],
            ["O3", "Eliminar la ambigüedad del fondeo", "Referencia de pago única por remesa y detección de duplicados"],
            ["O4", "Incorporar controles de cumplimiento", "Expediente KYC, revisión administrativa y registro de decisiones"],
            ["O5", "Garantizar trazabilidad y auditoría", "audit_logs, remittance_state_events y outbox"],
            ["O6", "Comunicar cada evento al usuario", "Notificación in-app y correo electrónico"],
            ["O7", "Operar con varias identidades visuales e idiomas", "6 temas y 2 idiomas (es/ru)"],
        ],
        widths=[1.2, 8.6, 6.7],
        font=8.4,
        center=(0,),
    ),
    lead("Alcance y exclusiones"),
    p(
        "El alcance incluye los corredores Rusia–Cuba en ambos sentidos, el fondeo por "
        "СБП C2P en sandbox y la totalidad del ciclo administrativo. Quedan fuera del "
        "alcance cerrado: la federación de identidad OIDC en producción, la confirmación "
        "bancaria real con el banco Sberbank, la conciliación automática contra extractos "
        "bancarios reales, el despliegue en infraestructura multi-región, el programa "
        "formal de continuidad de negocio y la certificación regulatoria en Rusia y Cuba, "
        "que requieren contratos, licencias y auditoría externa."
    ),
])

# ---------------------------------------------------------------- 1.3
B([
    h2("1.3. Capacidades funcionales principales"),
    p(
        "Las capacidades se agrupan en ocho módulos funcionales. La columna de estado "
        "distingue entre «implementado» (código desplegado y verificado), «sandbox» "
        "(operativo con proveedor simulado) y «diferido» (fuera del alcance de esta "
        "entrega)."
    ),
    tbl(
        ["Módulo", "Capacidades", "Estado"],
        [
            ["Identidad y acceso", "Registro, verificación de correo, inicio de sesión, segundo factor TOTP, recuperación de contraseña, cierre de sesión", "Implementado"],
            ["Perfil y KYC", "Datos personales, consentimientos, carga de documentos (PDF/JPG/PNG ≤ 5 MB), escaneo antimalware, cifrado en reposo, revisión administrativa", "Implementado"],
            ["Beneficiarios", "Alta, consulta, edición y baja lógica; límite de 20 por usuario; selección de país y banco con bandera", "Implementado"],
            ["Cotización", "Tasa oficial o manual, comisión del 3 %, importe mínimo 100 y máximo 50 000, validez de 900 s", "Implementado"],
            ["Remesas", "Creación, listado, detalle, estados, referencia única, ventana de pago de 6 h", "Implementado"],
            ["Fondeo y depósitos", "Orden de pago con referencia única, QR СБП C2P y EnZona, guardia contra duplicados, confirmación simulada", "Sandbox"],
            ["Cumplimiento y conciliación", "Controles por remesa, revisión, aprobación/rechazo, conciliación de depósitos y casos", "Implementado"],
            ["Administración y reportes", "Tasas e historial, métodos y cuentas de fondeo, usuarios, ajustes, panel y auditoría", "Implementado"],
            ["Notificaciones", "Bandeja in-app, contador de no leídas, campana en cabecera, correo por cada notificación", "Implementado"],
            ["Experiencia e identidad visual", "6 temas (claro/oscuro), 2 idiomas, cabecera fija, menú móvil, previsualización SEO/OG", "Implementado"],
            ["Autenticación federada OIDC", "Integración con proveedor corporativo", "Diferido"],
        ],
        widths=[4.2, 9.4, 3.0],
        font=8.2,
    ),
    note(
        "La plataforma no promete disponibilidad operativa de un banco concreto: el "
        "catálogo de métodos refleja lo que el código puede ejecutar, no un contrato "
        "bancario firmado."
    ),
])

# ---------------------------------------------------------------- 1.4
B([
    h2("1.4. Concreción del dominio de aplicación"),
    p(
        "El dominio se delimita por cuatro dimensiones: corredores, monedas, actores y "
        "reglas de negocio. Los corredores son Rusia → Cuba (RUB → CUP) y Cuba → Rusia "
        "(CUP → RUB). El sistema no opera otros corredores en esta etapa."
    ),
    lead("Entidades del dominio"),
    bul(
        "Usuario remitente: persona física registrada que origina la operación.",
        "Beneficiario: persona designada por el remitente para recibir los fondos, con "
        "país, método de desembolso y cuenta tokenizada.",
        "Cotización: propuesta económica con tasa, comisión, importe a debitar y "
        "vencimiento.",
        "Remesa: obligación económica nacida de la cotización aceptada; unidad de "
        "seguimiento y de auditoría.",
        "Orden de pago (depósito): instrucción de fondeo con referencia única y QR.",
        "Movimiento bancario: hecho objetivo registrado por el banco o el simulador.",
        "Caso de conciliación: discrepancia entre lo esperado y lo observado.",
        "Asiento contable: registro inmutable de doble partida.",
        "Expediente KYC: conjunto de documentos y decisión de cumplimiento.",
    ),
    lead("Parámetros operativos vigentes"),
    tbl(
        ["Parámetro", "Clave de configuración", "Valor vigente", "Observación"],
        [
            ["Ventana de pago", "operations.payment_window_hours", "6 h", "Rango 1–168; respaldo por variable de entorno"],
            ["Comisión", "pricing.fee_rate_percent", "3,00 %", "Aplicada sobre el importe enviado"],
            ["Importe mínimo", "pricing.minimum_send_amount", "100,00", "Moneda de envío"],
            ["Importe máximo", "pricing.maximum_send_amount", "50 000,00", "Moneda de envío"],
            ["Validez de cotización", "pricing.quote_validity_seconds", "900 s", "15 minutos"],
            ["Máximo de beneficiarios", "operations.max_beneficiaries", "20", "Por usuario"],
            ["Fuente de tasa", "pricing.exchange_rate_source", "official", "BCC con respaldo CBR"],
            ["Registros habilitados", "operations.registrations_enabled", "true", "Interruptor operativo"],
            ["Transferencias habilitadas", "operations.transfers_enabled", "true", "Interruptor operativo"],
            ["TTL de verificación", "security.verification_token_ttl_minutes", "30 min", "Correo de verificación"],
            ["Tema de plataforma", "appearance.theme", "aurora-dark", "Preferencia global"],
        ],
        widths=[3.6, 6.2, 2.6, 4.6],
        font=8.2,
    ),
    lead("Restricciones del sandbox"),
    p(
        "El único proveedor bancario registrado es un simulador (bank_code = simulator) "
        "en entorno sandbox, moneda RUB y modo de integración «simulated». La confirmación "
        "del depósito se realiza mediante el endpoint de simulación, no mediante un "
        "webhook bancario auténtico. En consecuencia, toda afirmación sobre tiempos de "
        "liquidación, disponibilidad de rails o conciliación automática con Sberbank debe "
        "entenderse como validada funcionalmente, no contractualmente."
    ),
])

# ---------------------------------------------------------------- 1.5
B([
    h2("1.5. Usuarios del sistema"),
    p(
        "El modelo de autorización distingue dos roles persistidos (customer y admin) y "
        "tres perfiles operativos que se derivan de la función ejercida. Un usuario con "
        "rol admin puede ejecutar tareas de administración, cumplimiento y conciliación; "
        "la separación de funciones es una recomendación organizativa y una mejora "
        "pendiente de implementación técnica."
    ),
    tbl(
        ["Rol / perfil", "Descripción", "Capacidades principales"],
        [
            ["Customer", "Cliente remitente registrado", "Gestionar perfil, beneficiarios y KYC; cotizar; crear remesas; generar y consultar órdenes de pago; recibir notificaciones"],
            ["Admin", "Administrador de plataforma", "Gestionar usuarios, tasas, métodos y cuentas de fondeo, ajustes y apariencia; consultar panel y auditoría"],
            ["Analista de cumplimiento", "Perfil operativo sobre rol admin", "Revisar expedientes KYC, aprobar o rechazar, registrar motivo"],
            ["Operador de conciliación", "Perfil operativo sobre rol admin", "Consultar depósitos y movimientos, resolver casos de conciliación"],
            ["Beneficiario", "Tercero destinatario", "No accede a la plataforma; recibe los fondos por el canal de desembolso"],
            ["Servicio bancario externo", "Sistema del proveedor", "Entrega eventos y movimientos; en sandbox, confirma por simulación"],
        ],
        widths=[3.6, 4.6, 8.3],
        font=8.2,
    ),
    lead("Matriz de permisos"),
    tbl(
        ["Operación", "Customer", "Admin", "Observación"],
        [
            ["Crear remesa", "Sí (propias)", "Sí", "Valida KYC si está exigido"],
            ["Ver remesa", "Solo propias", "Todas", "Filtro por propietario en la consulta"],
            ["Editar beneficiario", "Solo propios", "Sí", "Baja lógica"],
            ["Revisar KYC", "No", "Sí", "Requiere documento descargable"],
            ["Cambiar tasa", "No", "Sí", "Activa fuente manual"],
            ["Ajustes de plataforma", "No", "Sí", "Registro en auditoría"],
            ["Conciliar", "No", "Sí", "Cierra el caso con código"],
            ["Simular confirmación", "No", "Sí", "Solo entorno sandbox"],
        ],
        widths=[5.2, 3.4, 2.4, 5.5],
        font=8.4,
        center=(1, 2),
    ),
])

# ---------------------------------------------------------------- 1.6
B([
    h2("1.6. Plazos de conservación de la información"),
    p(
        "La política de conservación se define por naturaleza del dato. Los datos "
        "financieros y los expedientes de cumplimiento deben conservarse durante plazos "
        "superiores a los de la operación para atender requerimientos de supervisión, "
        "disputas y auditoría. Los plazos que se indican son la política técnica "
        "adoptada por el proyecto y deben ser ratificados por asesoría legal en Rusia y "
        "Cuba antes de la operación con clientes reales."
    ),
    tbl(
        ["Conjunto de datos", "Plazo de conservación", "Fundamento / tratamiento"],
        [
            ["Remesas y órdenes de pago", "10 años", "Trazabilidad financiera; sin borrado físico"],
            ["Asientos contables (ledger)", "10 años", "Registro inmutable; corrección por contraasiento"],
            ["Movimientos y eventos bancarios", "10 años", "Evidencia de conciliación"],
            ["Expedientes KYC y documentos", "5 años tras el cierre de la relación", "Cifrados; borrado seguro al vencer"],
            ["Consentimientos", "Mientras subsista la relación + 5 años", "Prueba del consentimiento"],
            ["Registros de auditoría", "5 años", "Solo adición; sin modificación"],
            ["Cotizaciones", "2 años", "Valor probatorio comercial"],
            ["Notificaciones", "2 años", "Trazabilidad de comunicación"],
            ["Claves de idempotencia", "24 h – 7 días", "Purga programada"],
            ["Tokens de verificación y sesión", "30 min – 24 h", "Uso único; expiración automática"],
            ["Copias de seguridad", "35 días", "Retención operativa; prueba de restauración pendiente"],
        ],
        widths=[5.4, 4.4, 6.7],
        font=8.2,
    ),
    note(
        "Los plazos de KYC y de prevención de blanqueo deben confirmarse con la normativa "
        "aplicable en cada jurisdicción; el sistema aporta los mecanismos técnicos, no la "
        "certificación legal."
    ),
])

# ---------------------------------------------------------------- 1.7
B([
    h2("1.7. Eventos que modifican el estado del sistema"),
    p(
        "Se entiende por evento todo hecho, interno o externo, que provoca una transición "
        "de estado persistida o una alteración relevante del dominio. El catálogo "
        "siguiente es la base del diseño de la máquina de estados y de la auditoría."
    ),
    tbl(
        ["Evento", "Origen", "Entidades afectadas", "Efecto"],
        [
            ["Registro de usuario", "API", "users, user_profiles", "Alta en estado pending; emisión de token"],
            ["Verificación de correo", "API", "users", "email_verified_at; paso a active"],
            ["Inicio de sesión", "API", "users, user_auth_challenges", "last_login_at; desafío 2FA si procede"],
            ["Presentación de KYC", "API", "kyc_cases, kyc_documents", "Estado submitted; notificación al usuario"],
            ["Revisión de KYC", "API (admin)", "kyc_cases", "approved / rejected; motivo; auditoría"],
            ["Cotización creada", "API", "remittance_quotes", "Estado issued; vencimiento a 900 s"],
            ["Remesa creada", "API", "remittances, remittance_state_events", "awaiting_payment; referencia única"],
            ["Orden de pago generada", "API", "deposit_requests", "pending; QR y vencimiento; guardia anti-duplicado"],
            ["Depósito confirmado", "API / webhook", "deposit_requests, remittances, ledger", "funds_confirmed; asientos idempotentes"],
            ["Revisión de cumplimiento", "API", "compliance_checks, remittances", "approved / rejected"],
            ["Pago al beneficiario", "API", "payout_orders, payout_attempts", "payout_pending → paid"],
            ["Conciliación", "API / proceso", "reconciliation_cases, remittances", "completed / exception"],
            ["Expiración de ventana", "Cron", "remittances, deposit_requests", "cancelled; motivo payment_window_expired"],
            ["Actualización de tasa", "Cron", "exchange_rates", "Nueva vigencia; no reescribe operaciones"],
            ["Cambio de ajustes", "API (admin)", "platform_settings", "Nuevo valor efectivo para operaciones futuras"],
            ["Cierre de sesión", "API", "user_auth_challenges", "Revocación del desafío"],
        ],
        widths=[3.6, 3.0, 5.4, 4.9],
        font=8.0,
    ),
    p(
        "Todo evento que afecte a una remesa genera una fila en remittance_state_events con "
        "estado de origen, estado de destino, actor —o nulo si es automático— y motivo. "
        "Los eventos sensibles generan además una fila en audit_logs con datos anteriores "
        "y posteriores en formato JSON."
    ),
])

# ---------------------------------------------------------------- 1.8
B([
    h2("1.8. Modelo de ciclo de vida del sistema"),
    p(
        "El ciclo de vida se modela como un autómata finito determinista sobre el estado "
        "de la remesa. La clase RemittanceStateMachine declara las transiciones permitidas "
        "y rechaza cualquier otra con una excepción de dominio, de modo que la base de "
        "datos no puede evolucionar a un estado inconsistente aunque un controlador "
        "contuviera un error."
    ),
    img(f"lifecycle_{LANG}.png", "Figura 1.1. Modelo de ciclo de vida de la remesa.", 16.2),
    lead("Estados y significado"),
    tbl(
        ["Estado", "Significado", "Estado siguiente admisible"],
        [
            ["awaiting_payment", "Remesa creada; pendiente de depósito", "compliance_review, cancelled"],
            ["compliance_review", "En revisión de cumplimiento", "approved, rejected, cancelled"],
            ["approved", "Aprobada; a la espera de fondos", "funds_confirmed, cancelled"],
            ["funds_confirmed", "Fondos recibidos y conciliados", "payout_pending, cancelled"],
            ["payout_pending", "Pago al beneficiario en curso", "paid, payout_failed"],
            ["payout_failed", "Intento de pago fallido", "payout_pending, cancelled"],
            ["paid", "Pago ejecutado", "reconciliation_pending"],
            ["reconciliation_pending", "Conciliación posterior al pago", "completed, reconciliation_exception"],
            ["reconciliation_exception", "Discrepancia detectada", "reconciliation_pending, completed"],
            ["completed", "Operación cerrada con éxito", "—"],
            ["rejected", "Rechazada por cumplimiento", "—"],
            ["cancelled", "Cancelada por el usuario o por expiración", "—"],
        ],
        widths=[4.2, 7.2, 5.1],
        font=8.2,
    ),
    lead("Reglas de expiración"),
    p(
        "Una remesa en awaiting_payment se cancela automáticamente cuando transcurre la "
        "ventana configurada —6 horas por defecto, configurable entre 1 y 168—. La "
        "cancelación se aplica por dos vías complementarias: un proceso programado cada "
        "10 minutos y una comprobación perezosa al listar o consultar remesas y al "
        "intentar generar una nueva orden de pago. Al cancelar, el sistema marca "
        "cancelled_at, fija failure_reason_code = payment_window_expired, registra el "
        "evento de estado, cancela las órdenes de pago pendientes o confirmadas y notifica "
        "al usuario por la aplicación y por correo."
    ),
    call(
        "Invariante de negocio",
        "Una remesa admite una sola orden de pago durante toda su vida. Si ya existe una, "
        "la API responde 409 Conflict con la referencia existente, incluso si la orden ha "
        "expirado. La interfaz muestra entonces el acceso «Ver orden de pago» en lugar de "
        "permitir una nueva emisión.",
    ),
])

# ---------------------------------------------------------------- 1.9
B([
    h2("1.9. Selección de herramientas de diseño"),
    p(
        "La selección de herramientas responde a criterios de madurez, coste total de "
        "propiedad, disponibilidad de personal cualificado y adecuación al dominio "
        "financiero. Se ha evitado la dependencia de tecnologías propietarias para la "
        "documentación y el modelado."
    ),
    tbl(
        ["Área", "Herramienta seleccionada", "Justificación"],
        [
            ["Modelado de datos", "Notación crow's foot / ERWin", "Estándar académico e industrial; legible por audiencia no técnica"],
            ["Diagramas", "Matplotlib (script versionado)", "Diagramas reproducibles, diffeables y sin dependencia de licencias"],
            ["Lenguaje backend", "PHP 8.3", "Tipado estricto, atributos, rendimiento adecuado; ecosistema Yii2"],
            ["Framework backend", "Yii2", "Migraciones, AR, validación, RBAC, consola; curva de aprendizaje contenida"],
            ["Base de datos", "PostgreSQL 17", "ACID, DECIMAL exacto, JSONB, CHECK, índices parciales"],
            ["Caché y cuotas", "Redis", "Latencia sub-milisegundo; contadores y TTL"],
            ["Frontend", "React 18 + TypeScript + Vite", "Componentización, tipado, compilación rápida"],
            ["Contenedores", "Docker Compose", "Paridad entre desarrollo y producción; aislamiento"],
            ["Proxy y TLS", "Caddy 2", "Certificados automáticos; configuración mínima"],
            ["Antimalware", "ClamAV", "Escaneo de documentos KYC antes del cifrado"],
            ["CI/CD", "GitHub Actions + GitHub Pages", "Despliegue del frontend y verificación automatizada"],
            ["Documentación", "OpenAPI 3, Markdown, python-docx", "Contratos legibles por máquina y documentos formales"],
            ["Modelado de estados", "Autómata finito en código", "Validación en dominio, no solo en la interfaz"],
        ],
        widths=[3.4, 4.8, 8.3],
        font=8.1,
    ),
])


# ===========================================================================
# CAPÍTULO 2 — REQUISITOS DEL SISTEMA
# ===========================================================================
B([
    h1("2. REQUISITOS DEL SISTEMA"),
    p(
        "Este capítulo especifica los requisitos funcionales y no funcionales, los casos "
        "de uso, las exigencias sobre las pantallas y los atributos de calidad. Los "
        "requisitos se identifican de forma unívoca para permitir su trazabilidad hacia "
        "el diseño, la implementación y las pruebas."
    ),
])

# ---------------------------------------------------------------- 2.1
B([
    h2("2.1. Requisitos funcionales"),
    p(
        "Se han identificado veinticuatro requisitos funcionales agrupados por área. La "
        "prioridad se expresa con la escala MoSCoW y el estado con la misma convención del "
        "capítulo anterior."
    ),
    tbl(
        ["ID", "Requisito", "Prioridad", "Estado"],
        [
            ["RF-01", "Registrar un usuario con correo y contraseña, con verificación por token", "Must", "Implementado"],
            ["RF-02", "Autenticar con segundo factor TOTP y códigos de recuperación", "Must", "Implementado"],
            ["RF-03", "Permitir la recuperación de contraseña mediante token de un solo uso", "Must", "Implementado"],
            ["RF-04", "Gestionar el perfil personal y los consentimientos", "Must", "Implementado"],
            ["RF-05", "Presentar KYC con documentos validados y escaneados", "Must", "Implementado"],
            ["RF-06", "Permitir la revisión administrativa del KYC con motivo", "Must", "Implementado"],
            ["RF-07", "Gestionar hasta 20 beneficiarios por usuario", "Must", "Implementado"],
            ["RF-08", "Cotizar con tasa oficial o manual, comisión y vencimiento", "Must", "Implementado"],
            ["RF-09", "Crear una remesa con referencia única e idempotencia", "Must", "Implementado"],
            ["RF-10", "Listar y consultar remesas propias con su estado", "Must", "Implementado"],
            ["RF-11", "Generar una orden de pago con QR СБП C2P", "Must", "Sandbox"],
            ["RF-12", "Impedir una segunda orden de pago para la misma remesa", "Must", "Implementado"],
            ["RF-13", "Cancelar automáticamente por expiración de la ventana", "Must", "Implementado"],
            ["RF-14", "Confirmar el depósito y conciliarlo con la remesa", "Must", "Sandbox"],
            ["RF-15", "Registrar controles de cumplimiento y su resultado", "Must", "Implementado"],
            ["RF-16", "Ejecutar el pago al beneficiario y registrar intentos", "Should", "Implementado"],
            ["RF-17", "Conciliar movimientos y resolver discrepancias", "Should", "Implementado"],
            ["RF-18", "Mantener un registro contable de doble partida idempotente", "Must", "Implementado"],
            ["RF-19", "Notificar en la aplicación cada evento relevante", "Must", "Implementado"],
            ["RF-20", "Enviar un correo por cada notificación generada", "Must", "Implementado"],
            ["RF-21", "Administrar tasas, métodos, cuentas y ajustes", "Must", "Implementado"],
            ["RF-22", "Ofrecer panel de indicadores y auditoría", "Should", "Implementado"],
            ["RF-23", "Soportar 6 temas visuales y 2 idiomas", "Could", "Implementado"],
            ["RF-24", "Permitir la federación de identidad OIDC", "Could", "Diferido"],
        ],
        widths=[1.5, 9.3, 2.2, 3.3],
        font=8.1,
        center=(0, 2, 3),
    ),
])

# ---------------------------------------------------------------- 2.1.1
B([
    h3("2.1.1. Diagramas de casos de uso"),
    p(
        "El diagrama siguiente representa los actores y los casos de uso del sistema. Se "
        "han agrupado en dos columnas: a la izquierda, los casos iniciados por el cliente; "
        "a la derecha, los iniciados por los perfiles administrativos y por el servicio "
        "bancario externo, que actúa como actor secundario."
    ),
    img(f"use_cases_{LANG}.png", "Figura 2.1. Diagrama de casos de uso de SEDERG_PAY.", 16.2),
    p(
        "La frontera del sistema delimita la responsabilidad de la plataforma. El servicio "
        "bancario externo no forma parte de SEDERG_PAY: participa como actor secundario "
        "porque entrega la confirmación del depósito. En el entorno actual esa "
        "confirmación procede de un simulador, lo que se representa explícitamente en el "
        "diagrama."
    ),
])

# ---------------------------------------------------------------- 2.1.2
B([
    h3("2.1.2. Descripción de los casos de uso"),
    p(
        "Se describen a continuación los casos de uso con mayor valor funcional. Cada "
        "descripción incluye actor, precondiciones, flujo principal, flujos alternativos y "
        "postcondición verificable."
    ),
    lead("CU-01. Registro y verificación de la cuenta"),
    tbl(
        ["Elemento", "Descripción"],
        [
            ["Actor", "Cliente (no autenticado)"],
            ["Precondición", "El correo no debe existir en users; los registros deben estar habilitados"],
            ["Flujo principal", "1) El cliente envía correo y contraseña. 2) El sistema valida formato y robustez. 3) Crea users en estado pending y user_profiles. 4) Emite token con TTL de 30 min. 5) Envía correo de verificación. 6) El cliente abre el enlace. 7) El sistema marca email_verified_at y activa la cuenta."],
            ["Alternativos", "Correo duplicado → 409. Token vencido → reenvío. Registros deshabilitados → 403."],
            ["Postcondición", "Usuario activo con correo verificado y perfil creado"],
        ],
        widths=[3.2, 13.3],
        font=8.2,
        first_bold=True,
    ),
    lead("CU-02. Presentación y revisión de KYC"),
    tbl(
        ["Elemento", "Descripción"],
        [
            ["Actor", "Cliente y analista de cumplimiento"],
            ["Precondición", "Sesión iniciada; almacén privado y clave PII configurados"],
            ["Flujo principal", "1) El cliente selecciona el tipo de documento. 2) El sistema valida MIME real, tamaño (1 B–5 MB) y firma. 3) Escanea con ClamAV. 4) Cifra y almacena fuera del document root. 5) Registra kyc_documents. 6) El cliente presenta el expediente. 7) El analista revisa y aprueba o rechaza con motivo. 8) Se notifica al usuario por aplicación y correo."],
            ["Alternativos", "Archivo infectado → rechazo y registro. ClamAV no disponible → fallo cerrado. Documento alterado → verificación SHA-256 fallida."],
            ["Postcondición", "Expediente con estado approved o rejected y decisión auditada"],
        ],
        widths=[3.2, 13.3],
        font=8.2,
        first_bold=True,
    ),
    lead("CU-03. Cotización de una remesa"),
    tbl(
        ["Elemento", "Descripción"],
        [
            ["Actor", "Cliente"],
            ["Precondición", "Sesión iniciada; KYC aprobado si SEDERG_KYC_REQUIRED=1"],
            ["Flujo principal", "1) El cliente indica corredor, importe y método de desembolso. 2) El sistema valida límites (100–50 000) y moneda. 3) Obtiene la tasa vigente según la fuente configurada. 4) Calcula comisión del 3 % y total a debitar. 5) Persiste remittance_quotes con vencimiento a 900 s. 6) Devuelve el desglose."],
            ["Alternativos", "Importe fuera de rango → 422. Sin tasa vigente → 503. Fuente manual activa → se usa la tasa manual."],
            ["Postcondición", "Cotización emitida y consumible una sola vez"],
        ],
        widths=[3.2, 13.3],
        font=8.2,
        first_bold=True,
    ),
    lead("CU-04. Creación de la remesa"),
    tbl(
        ["Elemento", "Descripción"],
        [
            ["Actor", "Cliente"],
            ["Precondición", "Cotización vigente y no consumida; beneficiario activo del mismo remitente"],
            ["Flujo principal", "1) El cliente confirma la cotización. 2) El sistema abre transacción. 3) Consume la cotización. 4) Genera public_id y referencia REM-AAAAMMDDHHMMSS-XXXXXX. 5) Inserta la remesa en awaiting_payment. 6) Registra el evento de estado. 7) Guarda la clave de idempotencia. 8) Confirma la transacción."],
            ["Alternativos", "Cotización vencida → 409. Clave de idempotencia repetida → se devuelve la respuesta original. Fallo de persistencia → rollback completo."],
            ["Postcondición", "Remesa creada con referencia única y evento inicial"],
        ],
        widths=[3.2, 13.3],
        font=8.2,
        first_bold=True,
    ),
    lead("CU-05. Generación de la orden de pago"),
    tbl(
        ["Elemento", "Descripción"],
        [
            ["Actor", "Cliente; servicio bancario como actor secundario"],
            ["Precondición", "Remesa en awaiting_payment y dentro de la ventana de pago"],
            ["Flujo principal", "1) El cliente solicita la orden. 2) El sistema comprueba si ya existe una orden para la remesa. 3) Si no existe, genera payment_reference PAY-XXXXXXXXXX, construye el QR СБП C2P y persiste deposit_requests en pending con vencimiento. 4) Devuelve los datos de pago. 5) El servicio bancario confirma. 6) El sistema marca confirmed y avanza la remesa."],
            ["Alternativos", "Orden existente → 409 con la referencia y acceso al detalle. Remesa expirada → cancelación y 409. Proveedor no disponible → 503 sin crear la orden."],
            ["Postcondición", "Orden única y trazable, o rechazo explícito sin duplicado"],
        ],
        widths=[3.2, 13.3],
        font=8.2,
        first_bold=True,
    ),
    lead("CU-06. Cancelación por expiración de la ventana"),
    tbl(
        ["Elemento", "Descripción"],
        [
            ["Actor", "Sistema (proceso programado o comprobación perezosa)"],
            ["Precondición", "Remesa en awaiting_payment con antigüedad superior a la ventana"],
            ["Flujo principal", "1) Se seleccionan las remesas vencidas con bloqueo FOR UPDATE. 2) Se verifica el vencimiento. 3) Se actualiza a cancelled con cancelled_at y failure_reason_code. 4) Se inserta el evento de estado. 5) Se cancelan las órdenes pendientes o confirmadas. 6) Se confirma la transacción. 7) Se notifica al usuario por aplicación y correo."],
            ["Alternativos", "Remesa ya no está en awaiting_payment → no se actúa. Fallo en una remesa → se registra y continúa con las demás."],
            ["Postcondición", "Remesa cancelada, órdenes cerradas y usuario informado"],
        ],
        widths=[3.2, 13.3],
        font=8.2,
        first_bold=True,
    ),
    lead("CU-07. Confirmación y conciliación del depósito"),
    tbl(
        ["Elemento", "Descripción"],
        [
            ["Actor", "Operador de conciliación / servicio bancario"],
            ["Precondición", "Orden de pago en pending con importe y referencia"],
            ["Flujo principal", "1) Se recibe el movimiento o la confirmación simulada. 2) Se valida la referencia, el importe, la moneda y la cuenta. 3) Se marca la orden como confirmed. 4) Se crean los asientos contables con clave de idempotencia. 5) La remesa pasa a funds_confirmed. 6) Se registra el evento."],
            ["Alternativos", "Importe discrepante → reconciliation_cases. Referencia desconocida → caso abierto. Duplicado → idempotencia, sin doble asiento."],
            ["Postcondición", "Depósito conciliado y contabilidad cuadrada"],
        ],
        widths=[3.2, 13.3],
        font=8.2,
        first_bold=True,
    ),
    lead("CU-08. Notificación al usuario"),
    tbl(
        ["Elemento", "Descripción"],
        [
            ["Actor", "Sistema"],
            ["Precondición", "Evento relevante con usuario destinatario identificado"],
            ["Flujo principal", "1) Se inserta la fila en notifications con título, cuerpo y datos JSON. 2) Se resuelve el correo y el nombre desde users y user_profiles. 3) Se compone el correo con la plantilla corporativa. 4) Se entrega por SMTP o API. 5) Se registra el resultado en el log de correo."],
            ["Alternativos", "Usuario sin correo → solo notificación in-app. Transporte incompleto en desarrollo → registro en mail-dev.log. Fallo de envío → se registra advertencia sin revertir la notificación."],
            ["Postcondición", "Notificación persistida e intento de correo registrado"],
        ],
        widths=[3.2, 13.3],
        font=8.2,
        first_bold=True,
    ),
    p(
        "El resto de casos de uso —inicio de sesión con segundo factor, gestión de "
        "beneficiarios, consulta de historial, administración de tasas, panel y auditoría— "
        "sigue la misma estructura y se documenta en el anexo de contratos de API "
        "(OpenAPI), que constituye la especificación ejecutable de las entradas, salidas y "
        "códigos de error."
    ),
])

# ---------------------------------------------------------------- 2.1.3
B([
    h3("2.1.3. Requisitos funcionales adicionales"),
    bul(
        "Idempotencia: toda creación de recursos críticos admite una clave de idempotencia "
        "con hash de solicitud y respuesta almacenada, de modo que un reintento devuelve el "
        "mismo resultado sin duplicar el efecto.",
        "Auditoría: los cambios sensibles registran actor, acción, entidad, dirección IP, "
        "agente, identificador de correlación y datos anteriores y posteriores.",
        "Baja lógica: los usuarios y beneficiarios no se eliminan físicamente; se marca "
        "deleted_at o un estado equivalente.",
        "Aislamiento por propietario: las consultas de remesas y beneficiarios filtran por "
        "el usuario autenticado, incluso cuando el identificador público es conocido.",
        "Aislamiento de secretos: las credenciales bancarias y las claves no se almacenan "
        "en la base de datos; solo se guardan referencias y máscaras.",
        "Moneda exacta: todos los importes se expresan en DECIMAL(20,2) y las tasas en "
        "DECIMAL(20,10); se prohíbe el uso de coma flotante.",
        "Historial de tasas: cada cambio de tasa conserva vigencia desde y hasta, fuente y "
        "usuario creador, y no reescribe operaciones anteriores.",
        "Doble canal de notificación: toda notificación in-app genera un correo, salvo que "
        "el usuario carezca de dirección.",
        "Multiidioma y tematización: la interfaz admite español y ruso, y seis variantes "
        "visuales aplicadas mediante tokens de diseño.",
        "Accesibilidad básica: etiquetas semánticas, foco visible, cierre por teclado y "
        "roles ARIA en los componentes emergentes.",
    ),
])

# ---------------------------------------------------------------- 2.2
B([
    h2("2.2. Requisitos de las pantallas"),
    p(
        "La interfaz se organiza en una aplicación de página única con navegación lateral "
        "en escritorio y menú desplegable en móvil. La cabecera es fija e incluye "
        "identidad, campana de notificaciones, conmutador de tema e idioma dentro del menú "
        "móvil. Cada pantalla define estados vacío, de carga y de error."
    ),
    tbl(
        ["Pantalla", "Contenido principal", "Requisitos específicos"],
        [
            ["Acceso", "Formulario de correo y contraseña; enlace a registro y recuperación", "Validación en línea; mensajes genéricos para no revelar existencia de cuentas"],
            ["Registro", "Correo, contraseña y aceptación de términos", "Indicador de robustez; verificación posterior por correo"],
            ["Resumen", "Saldo operativo, últimas remesas, tasa del día", "Carga diferida; esqueletos de carga"],
            ["Beneficiarios", "Lista, alta y edición con país y banco", "Selector con bandera; límite de 20; confirmación de baja"],
            ["Cotizar", "Importe, corredor, método y desglose", "Cálculo en tiempo real; temporizador de validez"],
            ["Remesas", "Lista filtrable y detalle con línea de tiempo", "Acción «Ver orden de pago» si existe depósito"],
            ["Orden de pago", "Importe, referencia, QR y vencimiento", "Copiar referencia; descargar QR; aviso de ventana"],
            ["KYC", "Estado del expediente y carga de documentos", "Validación de tipo y tamaño; progreso"],
            ["Notificaciones", "Bandeja y panel desplegable en la cabecera", "Contador de no leídas; marcar como leída; tema activo"],
            ["Perfil y seguridad", "Datos personales, contraseña y 2FA", "Confirmación por contraseña actual"],
            ["Administración", "Panel, tasas, métodos, usuarios, KYC y ajustes", "Acciones destructivas con confirmación"],
        ],
        widths=[3.4, 7.4, 5.7],
        font=8.1,
    ),
    lead("Estándares de interfaz"),
    bul(
        "Sistema de diseño único basado en tokens: superficies, líneas, tintas, acentos y "
        "sombras. Los componentes emergentes —incluida la ventana de notificaciones— "
        "consumen exclusivamente esos tokens, de modo que adoptan el tema activo en el "
        "momento de su generación.",
        "Temas disponibles: light, dark, aurora, aurora-dark, mulen y mulen-dark; el tema "
        "global lo define la administración y el usuario puede guardar una preferencia "
        "personal.",
        "Diseño responsivo con punto de ruptura principal en 960 px; la cabecera se "
        "convierte en barra fija y el menú en panel deslizante.",
        "Idiomas español y ruso con diccionario completo; el idioma se conserva entre "
        "sesiones.",
        "Previsualización para motores de búsqueda y redes sociales mediante metadatos "
        "Open Graph y una imagen de marca.",
    ),
])

# ---------------------------------------------------------------- 2.3
B([
    h2("2.3. Requisitos no funcionales"),
    p(
        "Los atributos de calidad se expresan como objetivos verificables. Cuando el "
        "objetivo depende de infraestructura externa —por ejemplo, la disponibilidad del "
        "proveedor bancario— se indica el supuesto correspondiente."
    ),
    tbl(
        ["Atributo", "Requisito", "Objetivo / umbral", "Verificación"],
        [
            ["Rendimiento", "Latencia de la API en operaciones de lectura", "p95 < 400 ms", "Medición en producción"],
            ["Rendimiento", "Creación de remesa", "p95 < 800 ms", "Prueba de carga"],
            ["Escalabilidad", "Crecimiento horizontal del backend", "Sin estado de sesión en proceso", "Diseño sin sesiones en memoria"],
            ["Disponibilidad", "API de producción", "≥ 99,5 % mensual", "Monitorización externa"],
            ["Integridad", "Exactitud monetaria", "Cero errores por redondeo", "DECIMAL y pruebas"],
            ["Seguridad", "Contraseñas", "Hash Argon2id o bcrypt coste ≥ 12", "Revisión de código"],
            ["Seguridad", "Segundo factor", "TOTP obligatorio para administradores", "Prueba funcional"],
            ["Seguridad", "Transporte", "TLS 1.2+ en todos los endpoints", "Escaneo TLS"],
            ["Seguridad", "Documentos KYC", "Cifrados en reposo y escaneados", "Inspección del volumen"],
            ["Seguridad", "Autorización", "Toda ruta valida rol y propiedad", "Pruebas de API"],
            ["Trazabilidad", "Auditoría de acciones sensibles", "100 % de las mutaciones administrativas", "Consulta SQL"],
            ["Observabilidad", "Healthcheck y logs estructurados", "Estado expuesto en /health", "Monitorización"],
            ["Portabilidad", "Despliegue reproducible", "Contenedores e imágenes versionadas", "Ensayo de despliegue"],
            ["Mantenibilidad", "Cobertura de pruebas del dominio", "≥ 70 % en servicios críticos", "PHPUnit"],
            ["Respaldo", "RPO / RTO", "RPO ≤ 24 h; RTO ≤ 4 h", "Simulacro pendiente"],
            ["Usabilidad", "Tareas críticas en móvil", "≤ 3 pasos hasta la orden de pago", "Prueba de usabilidad"],
            ["Internacionalización", "Cobertura de cadenas", "100 % de la interfaz en es/ru", "Revisión de diccionario"],
        ],
        widths=[3.0, 5.6, 4.4, 3.5],
        font=8.0,
    ),
    call(
        "Límites de preparación para producción",
        "El sistema está desplegado y monitorizado, pero la operación con clientes reales "
        "exige completar: confirmación bancaria real con Sberbank, conciliación contra "
        "extractos auténticos, rotación de secretos, copias cifradas fuera de sede con "
        "prueba de restauración, revisión de seguridad independiente y validación legal y "
        "regulatoria en ambas jurisdicciones.",
    ),
])
