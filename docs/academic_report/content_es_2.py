# -*- coding: utf-8 -*-
"""Contenido del informe académico — español, capítulos 3 y 4."""
from __future__ import annotations

from blocks import bul, call, code, h1, h2, h3, img, kpi, lead, note, num, p, tbl

LANG = "es"

BLOCKS = []
B = BLOCKS.extend


# ===========================================================================
# CAPÍTULO 3 — MODELO CONCEPTUAL-INFORMACIONAL
# ===========================================================================
B([
    h1("3. MODELO CONCEPTUAL-INFORMACIONAL DEL DOMINIO"),
    p(
        "El modelo conceptual-informacional describe qué información necesita el sistema "
        "para operar, con independencia de la tecnología de almacenamiento. Se construye "
        "a partir de las entidades de negocio identificadas en el capítulo 1 y de las "
        "reglas expresadas en los requisitos funcionales."
    ),
])

# ---------------------------------------------------------------- 3.1
B([
    h2("3.1. Diagrama entidad-relación del modelo"),
    p(
        "La figura presenta el núcleo del modelo con notación crow's foot. Se han omitido "
        "las entidades de soporte para preservar la legibilidad; su descripción completa "
        "figura en la tabla siguiente y en el diccionario de datos del capítulo 5."
    ),
    img(f"er_conceptual_{LANG}.png", "Figura 3.1. Modelo entidad-relación conceptual (núcleo).", 16.3),
    lead("Entidades del modelo conceptual"),
    tbl(
        ["Entidad", "Descripción", "Identificador", "Relaciones principales"],
        [
            ["País", "Jurisdicción de origen o destino", "id (SMALLINT)", "1:N usuarios, beneficiarios, conexiones"],
            ["Moneda", "Unidad monetaria ISO-4217", "code (CHAR 3)", "1:N tasas, cotizaciones, remesas"],
            ["Usuario", "Persona física con cuenta", "id / public_id", "1:1 perfil; 1:N beneficiarios, cotizaciones, remesas"],
            ["Perfil", "Datos personales y de residencia", "user_id", "1:1 usuario"],
            ["Beneficiario", "Destinatario designado", "id / public_id", "N:1 usuario y país; 1:N remesas"],
            ["Cotización", "Propuesta económica con vencimiento", "id / public_id", "N:1 usuario; 1:N remesas (opcional)"],
            ["Remesa", "Obligación económica y unidad de seguimiento", "id / public_id / reference", "N:1 remitente, beneficiario, cotización; 1:N depósitos, controles, pagos"],
            ["Orden de pago", "Instrucción de fondeo con referencia única", "id / public_id", "N:1 remesa y conexión; 1:1 movimiento (opcional)"],
            ["Conexión bancaria", "Canal técnico hacia un proveedor", "id", "1:N órdenes, movimientos, eventos, cursores"],
            ["Movimiento bancario", "Hecho objetivo informado por el banco", "id", "N:1 conexión; 1:N casos de conciliación"],
            ["Control de cumplimiento", "Verificación aplicada a una remesa", "id", "N:1 remesa"],
            ["Orden de pago al beneficiario", "Instrucción de desembolso", "id / public_id", "N:1 remesa y beneficiario; 1:N intentos"],
        ],
        widths=[3.4, 5.6, 3.4, 4.1],
        font=8.0,
    ),
    lead("Entidades de soporte"),
    tbl(
        ["Entidad", "Función"],
        [
            ["remittance_state_events", "Historial append-only de transiciones de estado con actor y motivo"],
            ["audit_logs", "Registro de acciones sensibles con datos anteriores y posteriores"],
            ["idempotency_keys", "Reintentos seguros con hash de solicitud y respuesta"],
            ["outbox_messages", "Patrón outbox para publicación fiable de eventos"],
            ["ledger_accounts / ledger_transactions / ledger_entries", "Contabilidad de doble partida inmutable"],
            ["wallets / wallet_ledger_entries", "Saldos por usuario o propósito con asientos idempotentes"],
            ["kyc_cases / kyc_documents", "Expediente de conocimiento del cliente y documentos cifrados"],
            ["notifications", "Bandeja in-app con datos JSON y estado de lectura"],
            ["user_consents", "Prueba de consentimientos informados"],
            ["platform_settings", "Parámetros operativos y de apariencia"],
            ["funding_payment_methods / platform_funding_accounts", "Catálogo de métodos y cuentas de fondeo"],
            ["exchange_rates", "Series de tasas con vigencia y fuente"],
            ["payout_orders / payout_attempts", "Desembolso y reintentos"],
            ["reconciliation_cases", "Discrepancias y su resolución"],
        ],
        widths=[7.2, 9.3],
        font=8.0,
    ),
])

# ---------------------------------------------------------------- 3.2
B([
    h2("3.2. Consultas principales a la base de datos (en lenguaje natural)"),
    p(
        "Se enumeran las consultas que la organización formula con mayor frecuencia sobre "
        "el modelo. Su formulación en lenguaje natural sirve de puente entre el usuario "
        "funcional y el diseñador; su traducción a SQL y a álgebra relacional se presenta "
        "en los capítulos 5 y 6."
    ),
    tbl(
        ["ID", "Consulta en lenguaje natural", "Frecuencia"],
        [
            ["C-01", "¿Qué remesas ha enviado un usuario concreto en un periodo, con su estado actual y su importe?", "Alta"],
            ["C-02", "¿Qué remesas están pendientes de depósito y cuánto tiempo les queda antes de cancelarse?", "Alta"],
            ["C-03", "¿Qué remesas se cancelaron automáticamente por expiración y en qué fecha?", "Media"],
            ["C-04", "¿Cuál es el importe total remitido por corredor y por mes?", "Alta"],
            ["C-05", "¿Qué órdenes de pago están pendientes, con qué referencia y qué usuario?", "Alta"],
            ["C-06", "¿Qué depósitos se recibieron sin una remesa asociada y requieren conciliación?", "Media"],
            ["C-07", "¿Cuál es la tasa vigente para un par de monedas y cuál fue su evolución histórica?", "Alta"],
            ["C-08", "¿Qué usuarios tienen un expediente KYC pendiente de revisión y desde cuándo?", "Alta"],
            ["C-09", "¿Cuál es el importe acumulado por usuario en las últimas 24 horas, para verificar el límite diario?", "Alta"],
            ["C-10", "¿Qué notificaciones no ha leído un usuario y cuántas son?", "Alta"],
            ["C-11", "¿Qué acciones administrativas se realizaron sobre tasas y ajustes en un periodo?", "Media"],
            ["C-12", "¿Cuál es el importe total pagado a beneficiarios por país de destino?", "Media"],
            ["C-13", "¿Qué movimientos bancarios no tienen caso de conciliación ni remesa asociada?", "Baja"],
            ["C-14", "¿Cuál es la antigüedad media de las remesas en cada estado?", "Media"],
        ],
        widths=[1.4, 12.4, 2.7],
        font=8.2,
        center=(0, 2),
    ),
])

# ---------------------------------------------------------------- 3.3
B([
    h2("3.3. Estimación de cardinalidades y de la potencia de entidades y relaciones"),
    p(
        "La estimación parte de los volúmenes observados en el entorno de producción en "
        "noviembre de 2026 y de un supuesto de crecimiento de 2 000 remesas mensuales en el "
        "primer año, con una tasa de retención de clientes del 60 % y una media de tres "
        "remesas por cliente y mes. Las cifras son órdenes de magnitud para dimensionar "
        "almacenamiento e índices, no una previsión comercial."
    ),
    tbl(
        ["Entidad", "Actual", "Año 1", "Año 3", "Supuesto de crecimiento"],
        [
            ["users", "8", "1 000", "10 000", "Alta progresiva de clientes"],
            ["user_profiles", "8", "1 000", "10 000", "1:1 con usuario"],
            ["beneficiaries", "9", "3 000", "30 000", "3 por usuario"],
            ["remittance_quotes", "12", "72 000", "360 000", "3 cotizaciones por remesa"],
            ["remittances", "8", "24 000", "120 000", "2 000/mes en año 1"],
            ["deposit_requests", "7", "24 000", "120 000", "1 por remesa"],
            ["bank_transactions", "0", "24 000", "120 000", "1 por depósito"],
            ["compliance_checks", "0", "50 000", "250 000", "2 por remesa"],
            ["payout_orders", "0", "24 000", "120 000", "1 por remesa pagada"],
            ["remittance_state_events", "16", "120 000", "600 000", "5 transiciones por remesa"],
            ["notifications", "13", "60 000", "300 000", "2,5 por remesa"],
            ["audit_logs", "131", "240 000", "1 200 000", "10 por remesa"],
            ["exchange_rates", "51", "1 500", "4 500", "4 actualizaciones diarias"],
            ["kyc_cases", "2", "1 000", "10 000", "1 por usuario"],
            ["kyc_documents", "6", "3 000", "30 000", "3 por expediente"],
            ["idempotency_keys", "45", "72 000", "360 000", "1 por creación"],
            ["ledger_entries", "0", "96 000", "480 000", "4 asientos por remesa"],
        ],
        widths=[4.2, 2.4, 2.8, 3.0, 4.1],
        font=8.1,
        center=(1, 2, 3),
    ),
    lead("Grado de las relaciones"),
    tbl(
        ["Relación", "Cardinalidad", "Participación", "Comentario"],
        [
            ["Usuario – Perfil", "1:1", "Total en perfil", "El perfil se crea con el usuario"],
            ["Usuario – Beneficiario", "1:N", "Parcial", "Máximo 20 activos"],
            ["Usuario – Cotización", "1:N", "Parcial", "Toda cotización tiene usuario"],
            ["Usuario – Remesa", "1:N", "Total en remesa", "Un remitente por remesa"],
            ["Cotización – Remesa", "1:N", "Opcional", "La remesa conserva su propia fotografía de importes"],
            ["Remesa – Depósito", "1:N (restringido a 1)", "Total", "Invariante de orden única"],
            ["Remesa – Evento de estado", "1:N", "Total", "Historial append-only"],
            ["Remesa – Control de cumplimiento", "1:N", "Parcial", "Puede requerir varios controles"],
            ["Remesa – Pago", "1:N", "Parcial", "Solo si la remesa se paga"],
            ["Pago – Intento", "1:N", "Total", "Cada intento se conserva"],
            ["Conexión – Movimiento", "1:N", "Parcial", "Movimientos por canal"],
            ["Movimiento – Caso de conciliación", "1:N", "Opcional", "Solo si hay discrepancia"],
            ["Remesa – Asiento contable", "1:N", "Total al fondear", "Doble partida"],
        ],
        widths=[5.0, 3.0, 3.3, 5.2],
        font=8.1,
        center=(1,),
    ),
    note(
        "La restricción «1:N restringido a 1» en la relación remesa–depósito se implementa "
        "en la capa de aplicación, no mediante una restricción de unicidad en la base, "
        "porque se conserva el histórico de órdenes canceladas con finalidad probatoria."
    ),
])


# ===========================================================================
# CAPÍTULO 4 — DISEÑO CONCEPTUAL
# ===========================================================================
B([
    h1("4. DISEÑO CONCEPTUAL"),
    p(
        "El diseño conceptual fija las convenciones, el paradigma de base de datos, los "
        "codificadores y la organización del modelo. Estas decisiones condicionan la "
        "calidad del esquema lógico y físico y se documentan aquí para justificar las "
        "elecciones del capítulo siguiente."
    ),
])

# ---------------------------------------------------------------- 4.1
B([
    h2("4.1. Convenciones de diseño adoptadas"),
    tbl(
        ["Convención", "Regla", "Motivación"],
        [
            ["Nomenclatura", "Tablas en plural y snake_case; columnas en snake_case", "Legibilidad y compatibilidad con PostgreSQL"],
            ["Clave primaria", "id numérico interno autoincremental", "Eficiencia de índices y estabilidad de FK"],
            ["Identificador público", "public_id UUID v4 en CHAR(36)", "Evita enumeración y filtración de volumen"],
            ["Claves naturales", "code en currencies y payment_methods; setting_key en ajustes", "Catálogos estables"],
            ["Importes", "DECIMAL(20,2)", "Exactitud monetaria; nunca FLOAT"],
            ["Tasas", "DECIMAL(20,10)", "Precisión suficiente para pares con muchas cifras"],
            ["Fechas", "timestamp sin zona, almacenado en UTC", "Consistencia entre servidores"],
            ["Estados", "VARCHAR con validación en dominio", "Evolución sin migraciones destructivas"],
            ["Baja lógica", "deleted_at o status", "Conservación probatoria"],
            ["Borrado referencial", "RESTRICT en datos financieros", "Impide perder historia"],
            ["Integridad declarativa", "CHECK, NOT NULL, UNIQUE y FK en la base", "Defensa en profundidad"],
            ["Idempotencia", "UNIQUE(scope, idempotency_key)", "Reintentos seguros"],
            ["Auditoría", "Tabla append-only con JSON de cambios", "Trazabilidad"],
            ["Secretos", "Nunca en la base; referencias y máscaras", "Reducción de superficie"],
            ["Zonas horarias", "Presentación en zona del usuario; cálculo en UTC", "Evita ambigüedad"],
            ["Codificación", "UTF-8 en base, conexión y aplicación", "Soporte cirílico y acentos"],
        ],
        widths=[3.4, 7.6, 5.5],
        font=8.1,
    ),
    call(
        "Convención de identificadores públicos",
        "Toda entidad expuesta a la API utiliza un public_id UUID v4 como identificador "
        "externo. El identificador numérico interno nunca se revela. Esta separación "
        "permite auditoría interna sin exponer la secuencia de negocio y facilita futuras "
        "migraciones de almacenamiento.",
    ),
])

# ---------------------------------------------------------------- 4.2
B([
    h2("4.2. Justificación de la elección del modelo de base de datos"),
    p(
        "El dominio es eminentemente relacional: existen entidades con identidad propia, "
        "relaciones muchos-a-uno y muchos-a-muchos, invariantes de integridad y consultas "
        "agregadas sobre importes. La naturaleza financiera exige atomicidad, "
        "consistencia, aislamiento y durabilidad (ACID), así como exactitud decimal. Un "
        "modelo documental o de clave-valor obligaría a reimplementar en la aplicación "
        "garantías que el motor relacional ofrece de forma nativa."
    ),
    tbl(
        ["Criterio", "Modelo relacional", "Alternativa NoSQL", "Decisión"],
        [
            ["Integridad transaccional", "ACID nativo", "Depende del producto; habitualmente eventual", "Relacional"],
            ["Exactitud monetaria", "DECIMAL exacto", "Frecuentemente binario o textual", "Relacional"],
            ["Consultas agregadas", "SQL declarativo y optimizador maduro", "Requiere procesamiento externo", "Relacional"],
            ["Relaciones complejas", "FK y JOIN", "Duplicación o referencias débiles", "Relacional"],
            ["Esquema", "Explícito y versionado", "Flexible pero sin garantías", "Relacional"],
            ["Datos semiestructurados", "JSONB cuando se requiere", "Nativo", "Relacional con JSONB"],
            ["Escalabilidad horizontal", "Réplicas y particionado", "Nativa en algunos productos", "Suficiente para el volumen previsto"],
        ],
        widths=[3.8, 4.4, 5.0, 3.3],
        font=8.1,
    ),
    p(
        "Se adopta, por tanto, el modelo relacional normalizado hasta tercera forma normal, "
        "con dos desnormalizaciones deliberadas y controladas: (i) la remesa conserva una "
        "copia de los importes, la tasa y la comisión de la cotización aceptada, para que "
        "el documento financiero sea inmutable frente a cambios posteriores de tarifas; y "
        "(ii) los payloads de webhooks, configuraciones de métodos y metadatos se almacenan "
        "en JSONB, por su naturaleza variable y su uso probatorio."
    ),
    lead("Formas normales"),
    bul(
        "1FN: todos los atributos son atómicos; los identificadores son escalares y las "
        "listas se modelan como relaciones.",
        "2FN: no existen dependencias parciales; las claves primarias son simples y las "
        "compuestas se limitan a tablas de detalle con dependencia completa.",
        "3FN: no existen dependencias transitivas; los datos de país y moneda se "
        "referencian, no se duplican.",
        "Excepciones documentadas: instantáneas financieras en remesas y payloads JSONB.",
    ),
])

# ---------------------------------------------------------------- 4.3
B([
    h2("4.3. Codificadores utilizados en el sistema"),
    p(
        "Los codificadores garantizan interoperabilidad y evitan ambigüedad. Se emplean "
        "estándares internacionales siempre que existen y se documentan los códigos "
        "propios del negocio."
    ),
    lead("Estándares internacionales"),
    tbl(
        ["Dominio", "Codificador", "Valores / formato", "Uso"],
        [
            ["Países", "ISO 3166-1 alpha-2 y alpha-3", "RU / RUS, CU / CUB", "countries.iso2 / iso3"],
            ["Monedas", "ISO 4217", "RUB, CUP, USD, EUR", "currencies.code"],
            ["Unidades menores", "ISO 4217 minor units", "2 decimales", "currencies.minor_units"],
            ["Teléfonos", "ITU-T E.164", "+7…, +53…", "users.phone_e164"],
            ["Fechas y horas", "ISO 8601 (UTC)", "AAAA-MM-DDThh:mm:ssZ", "Todos los timestamp"],
            ["Identificadores", "UUID v4 (RFC 4122)", "8-4-4-4-12 hexadecimal", "public_id"],
            ["Documentos de identidad", "Catálogo interno", "identity, proof_of_address, selfie", "kyc_documents.document_type"],
        ],
        widths=[3.2, 4.6, 4.5, 4.2],
        font=8.0,
    ),
    lead("Codificadores propios del negocio"),
    tbl(
        ["Codificador", "Formato / valores", "Ejemplo"],
        [
            ["Referencia de remesa", "REM-AAAAMMDDHHMMSS-XXXXXX", "REM-20261116085305-C62D3A"],
            ["Referencia de pago", "PAY-XXXXXXXXXX (hexadecimal)", "PAY-15CA416BEB"],
            ["Estado de usuario", "pending, active, suspended, closed", "active"],
            ["Estado de remesa", "12 estados del autómata", "awaiting_payment"],
            ["Estado de depósito", "pending, confirmed, cancelled", "pending"],
            ["Estado de KYC", "draft, submitted, approved, rejected", "submitted"],
            ["Estado de cumplimiento", "pending, approved, rejected", "approved"],
            ["Estado de pago", "pending, processing, paid, failed", "paid"],
            ["Dirección", "inbound, outbound, both", "inbound"],
            ["Motivo de fallo", "payment_window_expired, provider_error, …", "payment_window_expired"],
            ["Tipo de notificación", "remittance.cancelled.payment_timeout, kyc.reviewed, …", "remittance.cancelled.payment_timeout"],
            ["Método de fondeo", "ru_sbp_c2p, ru_bank_transfer, cu_instant_qr, cu_enzona, cu_bank_transfer, ru_sbp_qr", "ru_sbp_c2p"],
            ["Banco", "sberbank, vtb, alfa, simulator", "simulator"],
            ["Entorno", "sandbox, production", "sandbox"],
            ["Modo de integración", "api, host_to_host, statement_import, simulated", "simulated"],
            ["Tipo de documento", "identity, proof_of_address, selfie", "identity"],
            ["Tipo de caso de conciliación", "amount_mismatch, unknown_reference, duplicate, partial", "amount_mismatch"],
        ],
        widths=[4.2, 8.6, 3.7],
        font=8.0,
    ),
    note(
        "Los códigos de estado se almacenan como cadenas y se validan en la capa de "
        "dominio. Ello permite incorporar nuevos estados sin una migración destructiva y "
        "mantener compatibilidad con registros históricos."
    ),
])

# ---------------------------------------------------------------- 4.4
B([
    h2("4.4. Modelo conceptual de la base de datos"),
    p(
        "El modelo se organiza en seis grupos funcionales que reflejan la separación de "
        "responsabilidades del negocio. Esta agrupación guía la asignación de permisos, la "
        "política de respaldo y la evolución del esquema."
    ),
    tbl(
        ["Grupo", "Entidades", "Responsabilidad"],
        [
            ["Maestros", "countries, currencies, payment_methods, funding_payment_methods, platform_funding_accounts, platform_settings", "Catálogos y parámetros estables"],
            ["Identidad y acceso", "users, user_profiles, user_consents, user_auth_challenges, email_verification_tokens, password_reset_tokens", "Autenticación, perfil y consentimiento"],
            ["Operación", "beneficiaries, remittance_quotes, remittances, deposit_requests, remittance_state_events", "Ciclo transaccional del cliente"],
            ["Tesorería y banco", "bank_connections, bank_transactions, bank_webhook_events, bank_sync_cursors, payout_orders, payout_attempts", "Fondeo, desembolso y sincronización"],
            ["Control y contabilidad", "compliance_checks, reconciliation_cases, wallets, wallet_ledger_entries, ledger_accounts, ledger_transactions, ledger_entries", "Cumplimiento, conciliación y doble partida"],
            ["Soporte transversal", "audit_logs, idempotency_keys, outbox_messages, notifications, kyc_cases, kyc_documents, exchange_rates", "Auditoría, fiabilidad, comunicación y tasas"],
        ],
        widths=[3.3, 8.2, 5.0],
        font=8.0,
    ),
    lead("Reglas conceptuales invariantes"),
    num(
        "Todo importe debitado debe poder explicarse como suma de importe enviado y comisión.",
        "Toda remesa debe tener un remitente, un beneficiario, un país de origen y un país de destino.",
        "Toda orden de pago debe referenciar una remesa y una conexión bancaria.",
        "Todo asiento contable debe pertenecer a una transacción equilibrada (débito = crédito).",
        "Todo cambio de estado de remesa debe generar un evento con estado de origen y destino.",
        "Toda acción administrativa sensible debe generar un registro de auditoría.",
        "Ningún secreto bancario puede residir en la base de datos.",
        "Ninguna operación puede reescribir la tasa de una remesa ya creada.",
    ),
    call(
        "Coherencia con el capítulo 5",
        "El modelo conceptual aquí descrito se materializa en 39 relaciones físicas. El "
        "capítulo 5 presenta la correspondencia lógica —con claves y dependencias— y el "
        "capítulo 6 la implementación concreta en PostgreSQL, incluidas las restricciones "
        "y los índices.",
    ),
])
