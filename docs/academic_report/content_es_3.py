# -*- coding: utf-8 -*-
"""Contenido del informe académico — español, capítulos 5 y 6."""
from __future__ import annotations

from blocks import bul, call, code, h1, h2, h3, img, kpi, lead, note, num, p, tbl

LANG = "es"

BLOCKS = []
B = BLOCKS.extend


# ===========================================================================
# CAPÍTULO 5 — DISEÑO LÓGICO
# ===========================================================================
B([
    h1("5. DISEÑO LÓGICO"),
    p(
        "El diseño lógico traduce el modelo conceptual a un conjunto de relaciones con "
        "claves, dependencias e integridad declarativa, todavía independiente del motor. "
        "Se presentan el esquema lógico, los esquemas de relación, la notación relacional y "
        "las consultas en álgebra relacional."
    ),
])

# ---------------------------------------------------------------- 5.1
B([
    h2("5.1. Diagrama entidad-relación de la base de datos (ERWin Logical)"),
    p(
        "En la notación lógica, cada entidad se convierte en una relación, cada "
        "identificador en clave primaria y cada asociación en clave externa. La figura 5.1 "
        "presenta el diagrama lógico ERWin (núcleo con PK/FK); la tabla siguiente mantiene "
        "la representación textual completa de las relaciones del modelo."
    ),
    img(f"er_logical_{LANG}.png", "Figura 5.1. Diagrama entidad-relación lógico (ERWin Logical).", 16.3),
    tbl(
        ["Relación", "Atributos principales", "Clave primaria", "Claves externas"],
        [
            ["countries", "iso2, iso3, name, phone_code, is_active, created_at", "id", "—"],
            ["currencies", "code, name, minor_units, is_active", "code", "—"],
            ["users", "public_id, email, phone_e164, password_hash, status, role, preferred_language, country_id, verificaciones, 2FA, deleted_at", "id", "country_id → countries"],
            ["user_profiles", "user_id, first_name, last_name, middle_name, date_of_birth, residence_country_id, address_line, city, postal_code, nationality_country_id", "user_id", "user_id → users; residence_country_id → countries"],
            ["beneficiaries", "public_id, sender_user_id, country_id, nombres, contactos, payout_method_code, payout_account_token, last4, status", "id", "sender_user_id → users; country_id → countries"],
            ["payment_methods", "code, name, country_id, direction, requires_bank_account, is_active, configuration", "code", "country_id → countries"],
            ["exchange_rates", "base_currency, quote_currency, rate, source, valid_from, valid_until, created_by_user_id", "id", "monedas; created_by_user_id → users"],
            ["remittance_quotes", "public_id, user_id, países, send_amount, receive_amount, exchange_rate, fee_amount, total_debit_amount, payout_method_code, fee_mode, status, expires_at", "id", "user_id, países, monedas"],
            ["remittances", "public_id, reference, sender_user_id, beneficiary_id, quote_id, direction, países, importes, tasa, comisión, status, compliance_status, paid_at, completed_at, cancelled_at, failure_reason_code, metadata", "id", "sender_user_id, beneficiary_id, quote_id, países, monedas"],
            ["compliance_checks", "remittance_id, check_type, provider, status, risk_score, external_reference, summary, checked_at", "id", "remittance_id → remittances"],
            ["bank_connections", "bank_code, connection_name, environment, account_token, account_mask, account_currency, country_id, integration_mode, status", "id", "country_id → countries"],
            ["deposit_requests", "public_id, remittance_id, bank_connection_id, expected_amount, currency_code, payment_reference, payer_name, status, expires_at, matched_transaction_id, confirmed_at, funding_account_id, qr_payload, provider_payment_id", "id", "remittance_id, bank_connection_id, matched_transaction_id, funding_account_id"],
            ["bank_webhook_events", "bank_connection_id, provider_event_id, event_type, signature_valid, payload, processing_status, attempts, error", "id", "bank_connection_id"],
            ["bank_transactions", "bank_connection_id, provider_transaction_id, transaction_type, amount, currency_code, counterparty, masked_account, reference, value_date, provider_status, payload, source", "id", "bank_connection_id, currency_code"],
            ["reconciliation_cases", "bank_transaction_id, deposit_request_id, remittance_id, case_type, status, match_score, resolution_code, resolved_by_user_id", "id", "transacción, depósito, remesa, usuario"],
            ["wallets", "user_id, wallet_type, currency_code, status", "id", "user_id, currency_code"],
            ["wallet_ledger_entries", "wallet_id, remittance_id, bank_transaction_id, entry_type, direction, amount, currency_code, idempotency_key", "id", "wallet_id, remesa, movimiento, moneda"],
            ["payout_orders", "public_id, remittance_id, beneficiary_id, payout_method_code, provider, amount, currency_code, status, provider_reference", "id", "remesa, beneficiario, método, moneda"],
            ["payout_attempts", "payout_order_id, attempt_no, provider_request_id, status, request_payload, response_payload, error", "id", "payout_order_id"],
            ["bank_sync_cursors", "bank_connection_id, stream_name, cursor, last_synced_at, status", "id", "bank_connection_id"],
            ["idempotency_keys", "scope, idempotency_key, request_hash, response_code, response_body, resource_type, resource_id, expires_at", "id", "—"],
            ["audit_logs", "actor_user_id, action, entity_type, entity_id, ip_address, user_agent, correlation_id, before_data, after_data", "id", "actor_user_id → users"],
            ["remittance_state_events", "remittance_id, from_status, to_status, actor_user_id, reason, correlation_id", "id", "remesa, actor"],
            ["kyc_cases", "public_id, user_id, status, submitted_at, reviewed_at, reviewed_by_user_id, review_reason", "id", "user_id, reviewed_by_user_id"],
            ["kyc_documents", "public_id, kyc_case_id, document_type, storage_key, original_name, mime_type, file_size, sha256", "id", "kyc_case_id"],
            ["notifications", "public_id, user_id, type, title, body, data, is_read, read_at", "id", "user_id → users"],
            ["user_consents", "user_id, consent_type, version, accepted_at, ip_address", "id", "user_id"],
            ["platform_settings", "setting_key, setting_value, updated_by_user_id", "setting_key", "updated_by_user_id"],
            ["funding_payment_methods", "code, name, country_id, currency_code, method_type, provider_code, supports_dynamic_qr, configuration", "code", "country_id"],
            ["platform_funding_accounts", "public_id, funding_method_code, country_id, currency_code, holder, bank_name, account_mask, status", "id", "funding_method_code, country_id"],
            ["ledger_accounts", "code, name, account_type, currency_code, is_active", "code", "currency_code"],
            ["ledger_transactions", "public_id, reference_type, reference_id, status, posted_at", "id", "—"],
            ["ledger_entries", "transaction_id, account_code, direction, amount, currency_code, description", "id", "transaction_id, account_code"],
            ["outbox_messages", "event_type, aggregate_type, aggregate_id, payload, status, attempts, available_at", "id", "—"],
            ["user_auth_challenges", "user_id, purpose, challenge_hash, expires_at, consumed_at", "id", "user_id"],
            ["email_verification_tokens", "user_id, token_hash, expires_at, consumed_at", "id", "user_id"],
            ["password_reset_tokens", "user_id, token_hash, expires_at, consumed_at", "id", "user_id"],
        ],
        widths=[3.4, 7.3, 2.2, 4.0],
        font=7.4,
    ),
    note(
        "Se han abreviado algunos atributos repetitivos para mantener la tabla legible. El "
        "diccionario completo, columna a columna, se encuentra en backend/docs/modelo_fisico.md "
        "y en las migraciones versionadas."
    ),
])

# ---------------------------------------------------------------- 5.2
B([
    h2("5.2. Esquemas de relación de la base de datos (ERWin Physical)"),
    p(
        "Se detallan a continuación las relaciones de mayor criticidad con su tipo de dato, "
        "nulabilidad y valor por defecto, tal como existen en PostgreSQL 17. La figura 5.2 "
        "resume el esquema físico del núcleo; las tablas siguientes conservan el detalle textual."
    ),
    img(f"er_physical_{LANG}.png", "Figura 5.2. Esquema físico de relaciones principales (ERWin Physical).", 16.3),
    lead("Relación users"),
    tbl(
        ["Columna", "Tipo", "Nula", "Defecto", "Clave"],
        [
            ["id", "BIGSERIAL", "No", "secuencia", "PK"],
            ["public_id", "CHAR(36)", "No", "—", "UQ"],
            ["email", "VARCHAR(190)", "Sí", "NULL", "UQ"],
            ["phone_e164", "VARCHAR(20)", "Sí", "NULL", "UQ"],
            ["password_hash", "VARCHAR(255)", "No", "—", ""],
            ["status", "VARCHAR(20)", "No", "'pending'", ""],
            ["role", "VARCHAR(20)", "No", "'customer'", ""],
            ["preferred_language", "VARCHAR(10)", "No", "'es'", ""],
            ["country_id", "SMALLINT", "Sí", "NULL", "FK"],
            ["email_verified_at", "TIMESTAMP", "Sí", "NULL", ""],
            ["two_factor_enabled", "BOOLEAN", "No", "false", ""],
            ["two_factor_secret", "VARCHAR(255)", "Sí", "NULL", ""],
            ["last_login_at", "TIMESTAMP", "Sí", "NULL", ""],
            ["created_at / updated_at", "TIMESTAMP", "No", "CURRENT_TIMESTAMP", ""],
            ["deleted_at", "TIMESTAMP", "Sí", "NULL", ""],
        ],
        widths=[4.6, 4.2, 1.8, 4.2, 1.7],
        font=7.9,
        center=(2, 4),
    ),
    lead("Relación remittances"),
    tbl(
        ["Columna", "Tipo", "Nula", "Clave / restricción"],
        [
            ["id", "BIGSERIAL", "No", "PK"],
            ["public_id", "CHAR(36)", "No", "UQ"],
            ["reference", "VARCHAR(40)", "No", "UQ"],
            ["sender_user_id", "BIGINT", "No", "FK → users"],
            ["beneficiary_id", "BIGINT", "No", "FK → beneficiaries"],
            ["quote_id", "BIGINT", "Sí", "FK → remittance_quotes"],
            ["direction", "VARCHAR(10)", "No", "CHECK inbound/outbound/both"],
            ["source_country_id / destination_country_id", "SMALLINT", "No", "FK → countries"],
            ["send_amount / receive_amount", "DECIMAL(20,2)", "No", "CHECK > 0"],
            ["send_currency / receive_currency", "CHAR(3)", "No", "FK → currencies"],
            ["exchange_rate", "DECIMAL(20,10)", "No", "CHECK > 0"],
            ["fee_amount / total_debit_amount", "DECIMAL(20,2)", "No", "CHECK ≥ 0"],
            ["status", "VARCHAR(25)", "No", "Validado en dominio"],
            ["compliance_status", "VARCHAR(20)", "No", "pending/approved/rejected"],
            ["paid_at / completed_at / cancelled_at", "TIMESTAMP", "Sí", "—"],
            ["failure_reason_code", "VARCHAR(60)", "Sí", "payment_window_expired, …"],
            ["metadata", "JSONB", "Sí", "—"],
            ["created_at / updated_at", "TIMESTAMP", "No", "CURRENT_TIMESTAMP"],
        ],
        widths=[6.0, 4.0, 2.0, 4.5],
        font=7.9,
        center=(2,),
    ),
    lead("Relación deposit_requests"),
    tbl(
        ["Columna", "Tipo", "Nula", "Clave / restricción"],
        [
            ["id", "BIGSERIAL", "No", "PK"],
            ["public_id", "CHAR(36)", "No", "UQ"],
            ["remittance_id", "BIGINT", "No", "FK → remittances"],
            ["bank_connection_id", "BIGINT", "No", "FK → bank_connections"],
            ["expected_amount", "DECIMAL(20,2)", "No", "CHECK > 0"],
            ["currency_code", "CHAR(3)", "No", "FK → currencies"],
            ["payment_reference", "VARCHAR(80)", "No", "UQ"],
            ["payer_name", "VARCHAR(160)", "Sí", "—"],
            ["status", "VARCHAR(25)", "No", "pending/confirmed/cancelled"],
            ["expires_at", "TIMESTAMP", "Sí", "—"],
            ["matched_transaction_id", "BIGINT", "Sí", "FK → bank_transactions"],
            ["confirmed_at", "TIMESTAMP", "Sí", "—"],
            ["funding_account_id", "BIGINT", "Sí", "FK → platform_funding_accounts"],
            ["funding_method_code", "VARCHAR(40)", "Sí", "FK → funding_payment_methods"],
            ["account_snapshot", "JSONB", "Sí", "Instantánea de la cuenta"],
            ["qr_payload / qr_expires_at", "TEXT / TIMESTAMP", "Sí", "QR dinámico"],
            ["provider_payment_id", "VARCHAR(160)", "Sí", "—"],
        ],
        widths=[6.0, 4.0, 2.0, 4.5],
        font=7.9,
        center=(2,),
    ),
    lead("Relación notifications"),
    tbl(
        ["Columna", "Tipo", "Nula", "Clave / restricción"],
        [
            ["id", "BIGSERIAL", "No", "PK"],
            ["public_id", "CHAR(36)", "No", "UQ"],
            ["user_id", "BIGINT", "No", "FK → users (CASCADE)"],
            ["type", "VARCHAR(64)", "No", "Código de tipo"],
            ["title", "VARCHAR(190)", "No", "—"],
            ["body", "TEXT", "No", "—"],
            ["data", "JSONB", "Sí", "Contexto del evento"],
            ["is_read", "BOOLEAN", "No", "false"],
            ["read_at", "TIMESTAMP", "Sí", "—"],
            ["created_at", "TIMESTAMP", "No", "CURRENT_TIMESTAMP"],
        ],
        widths=[4.6, 4.6, 1.8, 5.5],
        font=7.9,
        center=(2,),
    ),
    lead("Relación remittance_state_events"),
    tbl(
        ["Columna", "Tipo", "Nula", "Clave / restricción"],
        [
            ["id", "BIGSERIAL", "No", "PK"],
            ["remittance_id", "BIGINT", "No", "FK → remittances (RESTRICT)"],
            ["from_status", "VARCHAR(25)", "Sí", "Estado de origen"],
            ["to_status", "VARCHAR(25)", "No", "Estado de destino"],
            ["actor_user_id", "BIGINT", "Sí", "FK → users"],
            ["reason", "VARCHAR(500)", "No", "Motivo legible"],
            ["correlation_id", "VARCHAR(100)", "Sí", "Traza distribuida"],
            ["created_at", "TIMESTAMP", "No", "CURRENT_TIMESTAMP"],
        ],
        widths=[4.6, 4.6, 1.8, 5.5],
        font=7.9,
        center=(2,),
    ),
    p(
        "Las restantes relaciones —beneficiaries, remittance_quotes, exchange_rates, "
        "compliance_checks, payout_orders, payout_attempts, reconciliation_cases, wallets, "
        "wallet_ledger_entries, ledger_accounts, ledger_transactions, ledger_entries, "
        "audit_logs, idempotency_keys, outbox_messages, platform_settings, "
        "funding_payment_methods, platform_funding_accounts, kyc_cases, kyc_documents, "
        "user_consents, user_auth_challenges, email_verification_tokens y "
        "password_reset_tokens— siguen idénticas convenciones: clave numérica interna, "
        "identificador público UUID cuando se expone, importes DECIMAL, marcas de tiempo "
        "UTC y claves externas con política de borrado explícita."
    ),
])

# ---------------------------------------------------------------- 5.3
B([
    h2("5.3. Esquema de la base de datos relacional"),
    p(
        "Se presenta el esquema en notación relacional. La clave primaria se marca con PK; "
        "las claves externas, con FK; y las restricciones de unicidad, con UQ. La figura 5.3 "
        "muestra la vista gráfica por dominios; el bloque siguiente conserva el esquema textual completo."
    ),
    img(f"schema_relational_{LANG}.png", "Figura 5.3. Esquema relacional por dominios funcionales.", 16.3),
    code(
        "MAESTROS\n"
        "  countries(id PK, iso2 UQ, iso3 UQ, name, phone_code, is_active, created_at)\n"
        "  currencies(code PK, name, minor_units, is_active, created_at)\n"
        "  payment_methods(code PK, name, country_id FK, direction, requires_bank_account,\n"
        "                  is_active, configuration, created_at)\n"
        "  platform_settings(setting_key PK, setting_value, updated_by_user_id FK, updated_at)\n"
        "  funding_payment_methods(code PK, name, country_id FK, currency_code FK,\n"
        "                  method_type, provider_code, supports_dynamic_qr, requires_reference,\n"
        "                  is_active, configuration)\n"
        "  platform_funding_accounts(id PK, public_id UQ, funding_method_code FK, country_id FK,\n"
        "                  currency_code FK, holder_name, bank_name, account_mask, status)\n"
        "\n"
        "IDENTIDAD\n"
        "  users(id PK, public_id UQ, email UQ, phone_e164 UQ, password_hash, status, role,\n"
        "        preferred_language, country_id FK, email_verified_at, phone_verified_at,\n"
        "        two_factor_enabled, two_factor_secret, last_login_at, created_at, updated_at,\n"
        "        deleted_at)\n"
        "  user_profiles(user_id PK FK, first_name, last_name, middle_name, date_of_birth,\n"
        "        residence_country_id FK, address_line, city, postal_code, nationality_country_id FK)\n"
        "  user_consents(id PK, user_id FK, consent_type, version, accepted_at, ip_address)\n"
        "  user_auth_challenges(id PK, user_id FK, purpose, challenge_hash, expires_at, consumed_at)\n"
        "  email_verification_tokens(id PK, user_id FK, token_hash, expires_at, consumed_at)\n"
        "  password_reset_tokens(id PK, user_id FK, token_hash, expires_at, consumed_at)\n"
        "\n"
        "OPERACIÓN\n"
        "  beneficiaries(id PK, public_id UQ, sender_user_id FK, country_id FK, first_name,\n"
        "        last_name, phone_e164, email, payout_method_code, payout_provider,\n"
        "        payout_account_token, payout_account_last4, status, created_at, updated_at)\n"
        "  remittance_quotes(id PK, public_id UQ, user_id FK, source_country_id FK,\n"
        "        destination_country_id FK, send_amount, send_currency FK, receive_amount,\n"
        "        receive_currency FK, exchange_rate, fee_amount, fee_currency FK,\n"
        "        total_debit_amount, payout_method_code, fee_mode, status, expires_at, created_at)\n"
        "  remittances(id PK, public_id UQ, reference UQ, sender_user_id FK, beneficiary_id FK,\n"
        "        quote_id FK, direction, source_country_id FK, destination_country_id FK,\n"
        "        send_amount, send_currency FK, receive_amount, receive_currency FK,\n"
        "        exchange_rate, fee_amount, fee_currency FK, total_debit_amount, status,\n"
        "        compliance_status, paid_at, completed_at, cancelled_at, failure_reason_code,\n"
        "        metadata, created_at, updated_at)\n"
        "  remittance_state_events(id PK, remittance_id FK, from_status, to_status,\n"
        "        actor_user_id FK, reason, correlation_id, created_at)\n"
        "  deposit_requests(id PK, public_id UQ, remittance_id FK, bank_connection_id FK,\n"
        "        expected_amount, currency_code FK, payment_reference UQ, payer_name, status,\n"
        "        expires_at, matched_transaction_id FK, confirmed_at, funding_account_id FK,\n"
        "        funding_method_code FK, account_snapshot, qr_payload, qr_expires_at,\n"
        "        provider_payment_id, created_at, updated_at)\n"
        "\n"
        "TESORERÍA Y BANCO\n"
        "  bank_connections(id PK, bank_code, connection_name, environment, account_token,\n"
        "        account_mask, account_currency FK, country_id FK, integration_mode, status,\n"
        "        last_success_at, last_error_code, last_error_at, configuration)\n"
        "  bank_transactions(id PK, bank_connection_id FK, provider_transaction_id,\n"
        "        transaction_type, amount, currency_code FK, counterparty, masked_account,\n"
        "        reference, description, booking_date, value_date, provider_status, payload, source)\n"
        "  bank_webhook_events(id PK, bank_connection_id FK, provider_event_id, event_type,\n"
        "        signature_valid, payload, processing_status, attempts, error)\n"
        "  bank_sync_cursors(id PK, bank_connection_id FK, stream_name, cursor, last_synced_at)\n"
        "  payout_orders(id PK, public_id UQ, remittance_id FK, beneficiary_id FK,\n"
        "        payout_method_code, provider, amount, currency_code FK, status,\n"
        "        provider_reference, requested_at, paid_at, error_code)\n"
        "  payout_attempts(id PK, payout_order_id FK, attempt_no, provider_request_id,\n"
        "        status, request_payload, response_payload, error, created_at)\n"
        "\n"
        "CONTROL Y CONTABILIDAD\n"
        "  compliance_checks(id PK, remittance_id FK, check_type, provider, status, risk_score,\n"
        "        external_reference, summary, checked_at, created_at)\n"
        "  reconciliation_cases(id PK, bank_transaction_id FK, deposit_request_id FK,\n"
        "        remittance_id FK, case_type, status, match_score, resolution_code,\n"
        "        resolution_notes, resolved_by_user_id FK, created_at, resolved_at)\n"
        "  wallets(id PK, user_id FK, wallet_type, currency_code FK, status, created_at)\n"
        "  wallet_ledger_entries(id PK, wallet_id FK, remittance_id FK, bank_transaction_id FK,\n"
        "        entry_type, direction, amount, currency_code FK, idempotency_key UQ, description)\n"
        "  ledger_accounts(code PK, name, account_type, currency_code FK, is_active)\n"
        "  ledger_transactions(id PK, public_id UQ, reference_type, reference_id, status, posted_at)\n"
        "  ledger_entries(id PK, transaction_id FK, account_code FK, direction, amount,\n"
        "        currency_code FK, description)\n"
        "\n"
        "SOPORTE\n"
        "  notifications(id PK, public_id UQ, user_id FK, type, title, body, data, is_read,\n"
        "        read_at, created_at)\n"
        "  kyc_cases(id PK, public_id UQ, user_id FK, status, submitted_at, reviewed_at,\n"
        "        reviewed_by_user_id FK, review_reason)\n"
        "  kyc_documents(id PK, public_id UQ, kyc_case_id FK, document_type, storage_key,\n"
        "        original_name, mime_type, file_size, sha256, created_at)\n"
        "  exchange_rates(id PK, base_currency FK, quote_currency FK, rate, source,\n"
        "        valid_from, valid_until, created_by_user_id FK, created_at)\n"
        "  audit_logs(id PK, actor_user_id FK, action, entity_type, entity_id, ip_address,\n"
        "        user_agent, correlation_id, before_data, after_data, created_at)\n"
        "  idempotency_keys(id PK, scope, idempotency_key, request_hash, response_code,\n"
        "        response_body, resource_type, resource_id, expires_at, created_at)\n"
        "  outbox_messages(id PK, event_type, aggregate_type, aggregate_id, payload, status,\n"
        "        attempts, available_at, created_at)"
    ),
])

# ---------------------------------------------------------------- 5.4
B([
    h2("5.4. Esquemas de las consultas principales en álgebra relacional"),
    p(
        "Se expresan en álgebra relacional las consultas de mayor valor analítico. Se "
        "utilizan σ para selección, π para proyección, ⋈ para reunión, ⟕ para reunión "
        "externa izquierda, γ para agrupación y agregación, y ρ para renombrado."
    ),
    lead("Q1. Remesas de un usuario con su estado e importes"),
    code(
        "π reference, status, send_amount, send_currency, created_at (\n"
        "    σ sender_user_id = u (remittances)\n"
        ")"
    ),
    lead("Q2. Remesas pendientes de depósito y su vencimiento"),
    code(
        "π reference, created_at, created_at + 6h ( expires_at ) (\n"
        "    σ status = 'awaiting_payment' (remittances)\n"
        ")"
    ),
    lead("Q3. Remesas con datos del beneficiario"),
    code(
        "remittances ⋈ beneficiary_id = beneficiaries.id beneficiaries\n"
        "π reference, status, send_amount, first_name, last_name, country_id"
    ),
    lead("Q4. Importe total y número de operaciones por corredor y mes"),
    code(
        "ρ month ← date_trunc('month', created_at) (\n"
        "    γ source_country_id, destination_country_id, month;\n"
        "      COUNT(*) AS operations, SUM(send_amount) AS total, AVG(fee_amount) AS avg_fee (\n"
        "        σ status ≠ 'cancelled' (remittances)\n"
        "    )\n"
        ")"
    ),
    lead("Q5. Tasa vigente de un par de monedas"),
    code(
        "π rate, source, valid_from (\n"
        "    σ base_currency = 'RUB' ∧ quote_currency = 'CUP'\n"
        "      ∧ (valid_until IS NULL ∨ valid_until > now()) (exchange_rates)\n"
        ")  ordenado por valid_from descendente, límite 1"
    ),
    lead("Q6. Notificaciones no leídas de un usuario"),
    code(
        "π title, type, created_at (\n"
        "    σ user_id = u ∧ is_read = false (notifications)\n"
        ")"
    ),
    lead("Q7. Importe acumulado por usuario en las últimas 24 horas"),
    code(
        "γ sender_user_id; SUM(send_amount) AS daily_total (\n"
        "    σ status ≠ 'cancelled' ∧ created_at ≥ now() − 24h (remittances)\n"
        ")"
    ),
    lead("Q8. Depósitos confirmados sin caso de conciliación"),
    code(
        "π payment_reference, expected_amount, confirmed_at (\n"
        "    ( σ status = 'confirmed' (deposit_requests) )\n"
        "    ⟕ deposit_request_id = id (reconciliation_cases)\n"
        "    σ reconciliation_cases.id IS NULL\n"
        ")"
    ),
    lead("Q9. Historial de estados de una remesa"),
    code(
        "π from_status, to_status, reason, created_at (\n"
        "    remittance_state_events ⋈ remittance_id = remittances.id\n"
        "    σ remittances.reference = r (remittances)\n"
        ")"
    ),
    lead("Q10. Expedientes KYC pendientes con su antigüedad"),
    code(
        "ρ age ← now() − submitted_at (\n"
        "  π public_id, user_id, submitted_at, age (\n"
        "    kyc_cases ⋈ user_id = users.id users\n"
        "    σ kyc_cases.status = 'submitted' (kyc_cases)\n"
        "  )\n"
        ")"
    ),
    note(
        "Las expresiones anteriores son esquemas conceptuales; su traducción ejecutable a "
        "SQL, con las funciones concretas de PostgreSQL, se presenta en el apartado 6.5."
    ),
])


# ===========================================================================
# CAPÍTULO 6 — DISEÑO FÍSICO
# ===========================================================================
B([
    h1("6. DISEÑO FÍSICO"),
    p(
        "El diseño físico materializa el esquema lógico en PostgreSQL 17: elección del "
        "motor, creación de la base, definición de tablas, procesos ETL, consultas SQL, "
        "estimación de tamaños, arquitectura de despliegue y catálogo de informes."
    ),
])

# ---------------------------------------------------------------- 6.1
B([
    h2("6.1. Justificación de la elección del SGBD"),
    p(
        "Se evaluaron cinco alternativas. La decisión pondera integridad transaccional, "
        "exactitud decimal, capacidad de consulta analítica, coste y madurez operativa."
    ),
    tbl(
        ["Criterio", "PostgreSQL 17", "MySQL 8", "TiDB", "SQL Server", "MongoDB"],
        [
            ["ACID completo", "Sí", "Sí (InnoDB)", "Sí (distribuido)", "Sí", "Parcial"],
            ["DECIMAL exacto", "Sí", "Sí", "Sí", "Sí", "Decimal128"],
            ["JSONB indexable", "Sí (GIN)", "Sí", "Sí", "Sí", "Nativo"],
            ["CHECK complejos", "Sí", "Sí (8.0.16+)", "Sí", "Sí", "No"],
            ["Índices parciales", "Sí", "No", "No", "Sí (filtrados)", "Parcial"],
            ["Réplicas y alta disponibilidad", "Sí", "Sí", "Nativo", "Sí", "Sí"],
            ["Coste de licencia", "Nulo", "Nulo", "Nulo", "Alto", "Nulo/SSPL"],
            ["Madurez y comunidad", "Alta", "Alta", "Media", "Alta", "Alta"],
            ["Adecuación al dominio", "Muy alta", "Alta", "Media", "Alta", "Baja"],
        ],
        widths=[4.0, 3.0, 2.6, 2.4, 2.6, 2.4],
        font=7.8,
        center=(1, 2, 3, 4, 5),
    ),
    p(
        "PostgreSQL 17 se selecciona por su cumplimiento ACID sin configuraciones "
        "especiales, su tipo NUMERIC de precisión arbitraria, sus restricciones CHECK y "
        "claves externas con políticas de borrado, sus índices parciales —útiles para "
        "consultas de pendientes— y su soporte JSONB con índices GIN para payloads "
        "bancarios. La ausencia de coste de licencia y la disponibilidad de la imagen "
        "oficial en contenedores reducen el coste total de propiedad."
    ),
    call(
        "Nota sobre TiDB",
        "El repositorio conserva un plan de despliegue compatible con TiDB y GitHub Pages. "
        "La implementación actual usa PostgreSQL 17; el esquema evita construcciones "
        "exclusivas que impedirían una portabilidad razonable, y la capa de acceso a datos "
        "registra un esquema compatible para PostgreSQL.",
    ),
])

# ---------------------------------------------------------------- 6.2
B([
    h2("6.2. Creación de la base de datos"),
    p(
        "La base se crea con codificación UTF-8 y configuración regional determinista. El "
        "usuario de aplicación no es superusuario y opera sobre un único esquema. Las "
        "credenciales se inyectan por variables de entorno y nunca se versionan."
    ),
    code(
        "-- 1. Base de datos y codificación\n"
        "CREATE DATABASE sederg_pay\n"
        "    WITH ENCODING 'UTF8'\n"
        "         LC_COLLATE 'C'\n"
        "         LC_CTYPE 'C'\n"
        "         TEMPLATE template0;\n"
        "\n"
        "-- 2. Rol de aplicación con privilegios mínimos\n"
        "CREATE ROLE sederg_app LOGIN PASSWORD :'app_password';\n"
        "GRANT CONNECT ON DATABASE sederg_pay TO sederg_app;\n"
        "GRANT USAGE ON SCHEMA public TO sederg_app;\n"
        "ALTER DEFAULT PRIVILEGES IN SCHEMA public\n"
        "    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO sederg_app;\n"
        "ALTER DEFAULT PRIVILEGES IN SCHEMA public\n"
        "    GRANT USAGE, SELECT ON SEQUENCES TO sederg_app;\n"
        "\n"
        "-- 3. Zona horaria de sesión\n"
        "SET TIME ZONE 'UTC';\n"
        "\n"
        "-- 4. Aplicación de migraciones (Yii2)\n"
        "-- php yii migrate --migrationPath=@app/migrations\n"
        "-- php yii migrate/history --migrationPath=@app/migrations"
    ),
    tbl(
        ["Elemento", "Valor", "Observación"],
        [
            ["Motor", "PostgreSQL 17", "Imagen postgres:17-alpine"],
            ["Base de datos", "sederg_pay", "Una base por entorno"],
            ["Codificación", "UTF8", "Soporte cirílico y acentos"],
            ["Colación", "C", "Comparaciones deterministas"],
            ["Zona horaria", "UTC", "Cálculo uniforme"],
            ["Usuario de aplicación", "sederg_app", "Sin privilegios de superusuario"],
            ["Migraciones", "21 aplicadas", "Versionadas en backend/migrations"],
            ["Relaciones", "39", "Incluye tablas de soporte y de framework"],
        ],
        widths=[4.4, 4.0, 8.1],
        font=8.2,
        first_bold=True,
    ),
])

# ---------------------------------------------------------------- 6.3
B([
    h2("6.3. Creación de tablas"),
    p(
        "Se reproduce el DDL de las tablas núcleo. Las definiciones respetan la "
        "nomenclatura, los tipos y las restricciones descritas en el capítulo 5 y son "
        "equivalentes a las migraciones aplicadas en producción."
    ),
    lead("Catálogos"),
    code(
        "CREATE TABLE countries (\n"
        "    id          SMALLINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,\n"
        "    iso2        CHAR(2)      NOT NULL,\n"
        "    iso3        CHAR(3)      NOT NULL,\n"
        "    name        VARCHAR(100) NOT NULL,\n"
        "    phone_code  VARCHAR(8),\n"
        "    is_active   BOOLEAN      NOT NULL DEFAULT TRUE,\n"
        "    created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP\n"
        ");\n"
        "CREATE UNIQUE INDEX ux_countries_iso2 ON countries (iso2);\n"
        "CREATE UNIQUE INDEX ux_countries_iso3 ON countries (iso3);\n"
        "\n"
        "CREATE TABLE currencies (\n"
        "    code        CHAR(3)      PRIMARY KEY,\n"
        "    name        VARCHAR(60)  NOT NULL,\n"
        "    minor_units SMALLINT     NOT NULL DEFAULT 2,\n"
        "    is_active   BOOLEAN      NOT NULL DEFAULT TRUE,\n"
        "    created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP\n"
        ");"
    ),
    lead("Identidad"),
    code(
        "CREATE TABLE users (\n"
        "    id                  BIGSERIAL    PRIMARY KEY,\n"
        "    public_id           CHAR(36)     NOT NULL,\n"
        "    email               VARCHAR(190),\n"
        "    phone_e164          VARCHAR(20),\n"
        "    password_hash       VARCHAR(255) NOT NULL,\n"
        "    status              VARCHAR(20)  NOT NULL DEFAULT 'pending',\n"
        "    role                VARCHAR(20)  NOT NULL DEFAULT 'customer',\n"
        "    preferred_language  VARCHAR(10)  NOT NULL DEFAULT 'es',\n"
        "    country_id          SMALLINT,\n"
        "    email_verified_at   TIMESTAMP,\n"
        "    phone_verified_at   TIMESTAMP,\n"
        "    two_factor_enabled  BOOLEAN      NOT NULL DEFAULT FALSE,\n"
        "    two_factor_secret   VARCHAR(255),\n"
        "    last_login_at       TIMESTAMP,\n"
        "    created_at          TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,\n"
        "    updated_at          TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,\n"
        "    deleted_at          TIMESTAMP,\n"
        "    CONSTRAINT fk_users_country FOREIGN KEY (country_id)\n"
        "        REFERENCES countries (id) ON DELETE SET NULL\n"
        ");\n"
        "CREATE UNIQUE INDEX ux_users_public_id ON users (public_id);\n"
        "CREATE UNIQUE INDEX ux_users_email     ON users (email);\n"
        "CREATE UNIQUE INDEX ux_users_phone     ON users (phone_e164);\n"
        "CREATE INDEX ix_users_status_created   ON users (status, created_at);"
    ),
    lead("Operación"),
    code(
        "CREATE TABLE remittances (\n"
        "    id                      BIGSERIAL    PRIMARY KEY,\n"
        "    public_id               CHAR(36)     NOT NULL,\n"
        "    reference               VARCHAR(40)  NOT NULL,\n"
        "    sender_user_id          BIGINT       NOT NULL,\n"
        "    beneficiary_id          BIGINT       NOT NULL,\n"
        "    quote_id                BIGINT,\n"
        "    direction               VARCHAR(10)  NOT NULL,\n"
        "    source_country_id       SMALLINT     NOT NULL,\n"
        "    destination_country_id  SMALLINT     NOT NULL,\n"
        "    send_amount             NUMERIC(20,2) NOT NULL CHECK (send_amount > 0),\n"
        "    send_currency           CHAR(3)      NOT NULL,\n"
        "    receive_amount          NUMERIC(20,2) NOT NULL CHECK (receive_amount > 0),\n"
        "    receive_currency        CHAR(3)      NOT NULL,\n"
        "    exchange_rate           NUMERIC(20,10) NOT NULL CHECK (exchange_rate > 0),\n"
        "    fee_amount              NUMERIC(20,2) NOT NULL CHECK (fee_amount >= 0),\n"
        "    fee_currency            CHAR(3)      NOT NULL,\n"
        "    total_debit_amount      NUMERIC(20,2) NOT NULL CHECK (total_debit_amount > 0),\n"
        "    status                  VARCHAR(25)  NOT NULL,\n"
        "    compliance_status       VARCHAR(20)  NOT NULL DEFAULT 'pending',\n"
        "    paid_at                 TIMESTAMP,\n"
        "    completed_at            TIMESTAMP,\n"
        "    cancelled_at            TIMESTAMP,\n"
        "    failure_reason_code     VARCHAR(60),\n"
        "    metadata                JSONB,\n"
        "    created_at              TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,\n"
        "    updated_at              TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,\n"
        "    CONSTRAINT fk_remittances_sender FOREIGN KEY (sender_user_id) REFERENCES users (id),\n"
        "    CONSTRAINT fk_remittances_benef  FOREIGN KEY (beneficiary_id) REFERENCES beneficiaries (id),\n"
        "    CONSTRAINT fk_remittances_quote  FOREIGN KEY (quote_id) REFERENCES remittance_quotes (id),\n"
        "    CONSTRAINT ck_remittances_direction CHECK (direction IN ('inbound','outbound','both'))\n"
        ");\n"
        "CREATE UNIQUE INDEX ux_remittances_public_id ON remittances (public_id);\n"
        "CREATE UNIQUE INDEX ux_remittances_reference ON remittances (reference);\n"
        "CREATE INDEX ix_remittances_sender  ON remittances (sender_user_id, status);\n"
        "CREATE INDEX ix_remittances_status  ON remittances (status, created_at);"
    ),
    lead("Depósitos y notificaciones"),
    code(
        "CREATE TABLE deposit_requests (\n"
        "    id                    BIGSERIAL    PRIMARY KEY,\n"
        "    public_id             CHAR(36)     NOT NULL,\n"
        "    remittance_id         BIGINT       NOT NULL,\n"
        "    bank_connection_id    BIGINT       NOT NULL,\n"
        "    expected_amount       NUMERIC(20,2) NOT NULL CHECK (expected_amount > 0),\n"
        "    currency_code         CHAR(3)      NOT NULL,\n"
        "    payment_reference     VARCHAR(80)  NOT NULL,\n"
        "    payer_name            VARCHAR(160),\n"
        "    status                VARCHAR(25)  NOT NULL DEFAULT 'pending',\n"
        "    expires_at            TIMESTAMP,\n"
        "    matched_transaction_id BIGINT,\n"
        "    confirmed_at          TIMESTAMP,\n"
        "    funding_account_id    BIGINT,\n"
        "    funding_method_code   VARCHAR(40),\n"
        "    account_snapshot      JSONB,\n"
        "    qr_payload            TEXT,\n"
        "    created_at            TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,\n"
        "    updated_at            TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP\n"
        ");\n"
        "CREATE UNIQUE INDEX ux_deposit_public_id ON deposit_requests (public_id);\n"
        "CREATE UNIQUE INDEX ux_deposit_reference ON deposit_requests (payment_reference);\n"
        "CREATE INDEX ix_deposit_status_expiry   ON deposit_requests (status, expires_at);\n"
        "CREATE INDEX ix_deposit_remittance      ON deposit_requests (remittance_id);\n"
        "\n"
        "CREATE TABLE notifications (\n"
        "    id         BIGSERIAL    PRIMARY KEY,\n"
        "    public_id  CHAR(36)     NOT NULL,\n"
        "    user_id    BIGINT       NOT NULL,\n"
        "    type       VARCHAR(64)  NOT NULL,\n"
        "    title      VARCHAR(190) NOT NULL,\n"
        "    body       TEXT         NOT NULL,\n"
        "    data       JSONB,\n"
        "    is_read    BOOLEAN      NOT NULL DEFAULT FALSE,\n"
        "    read_at    TIMESTAMP,\n"
        "    created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,\n"
        "    CONSTRAINT fk_notifications_user FOREIGN KEY (user_id)\n"
        "        REFERENCES users (id) ON DELETE CASCADE\n"
        ");\n"
        "CREATE UNIQUE INDEX ux_notifications_public_id ON notifications (public_id);\n"
        "CREATE INDEX ix_notifications_user_read ON notifications (user_id, is_read, created_at);"
    ),
    p(
        "El conjunto completo asciende a 39 relaciones. Además de las reproducidas, "
        "incluye beneficiaries, remittance_quotes, exchange_rates, compliance_checks, "
        "bank_connections, bank_transactions, bank_webhook_events, bank_sync_cursors, "
        "reconciliation_cases, wallets, wallet_ledger_entries, payout_orders, "
        "payout_attempts, idempotency_keys, audit_logs, user_consents, "
        "remittance_state_events, ledger_accounts, ledger_transactions, ledger_entries, "
        "outbox_messages, kyc_cases, kyc_documents, user_profiles, platform_settings, "
        "funding_payment_methods, platform_funding_accounts, user_auth_challenges, "
        "email_verification_tokens, password_reset_tokens, payment_methods, countries, "
        "currencies y la tabla técnica de migraciones."
    ),
])

# ---------------------------------------------------------------- 6.4
B([
    h2("6.4. Procesos ETL de carga de la base de datos"),
    p(
        "La plataforma distingue dos regímenes de carga: una carga inicial por lotes, "
        "ejecutada por migraciones y semillas, y una carga incremental continua, "
        "alimentada por webhooks, consultas programadas y acciones de usuario."
    ),
    h3("6.4.1. Diseño de los procesos ETL"),
    img(f"etl_{LANG}.png", "Figura 6.1. Diseño del proceso ETL de SEDERG_PAY.", 16.2),
    tbl(
        ["Etapa", "Entradas", "Transformaciones", "Salidas"],
        [
            ["Extracción", "BCC (tasa oficial), CBR (respaldo), webhook del proveedor, carga manual", "Lectura HTTP, validación de firma, normalización de campos", "Registros crudos en memoria"],
            ["Transformación", "Registros crudos", "Conversión de tipos, ISO-4217, deduplicación por clave, cálculo de comisión y total", "Entidades validadas"],
            ["Carga", "Entidades validadas", "Inserción idempotente, actualización de vigencia, bloqueo optimista", "exchange_rates, bank_transactions, deposit_requests"],
            ["Post-proceso", "Filas cargadas", "Conciliación, transición de estado, notificación y auditoría", "remittance_state_events, notifications, audit_logs"],
        ],
        widths=[2.8, 4.6, 6.0, 4.1],
        font=7.9,
    ),
    lead("Reglas de fiabilidad"),
    bul(
        "Idempotencia: cada carga incremental se identifica por una clave única "
        "(bank_connection_id, provider_event_id) o (scope, idempotency_key); un reintento "
        "no duplica el efecto.",
        "Orden y atomicidad: la confirmación de un depósito, la transición de la remesa y "
        "los asientos contables se ejecutan en una sola transacción.",
        "Reintentos: los eventos fallidos se conservan con contador de intentos y error; "
        "el proceso programado los reintenta con retroceso exponencial.",
        "Fallo cerrado: si la verificación de firma o el escaneo antimalware no pueden "
        "ejecutarse, la carga se rechaza.",
        "Trazabilidad: cada lote registra hora de inicio, fin, filas leídas, insertadas, "
        "actualizadas y rechazadas.",
        "Separación de responsabilidades: la extracción no escribe en las tablas de "
        "negocio; solo la etapa de carga lo hace.",
    ),
    lead("Planificación de procesos"),
    tbl(
        ["Proceso", "Comando / disparador", "Frecuencia", "Efecto"],
        [
            ["Actualización de tasas", "php yii rates/update", "Cada 6 h (servicio rate-updater)", "Nueva fila en exchange_rates"],
            ["Expiración de remesas", "php yii remittances/expire", "Cada 10 min (cron)", "Cancelación y notificación"],
            ["Migraciones y semillas", "php yii migrate", "Por despliegue", "Catálogos y esquema"],
            ["Confirmación de depósito", "POST /deposits/{id}/simulate-confirmation o webhook", "Por evento", "Estado y asientos"],
            ["Conciliación", "POST /remittances/{id}/reconcile", "Por evento o manual", "Cierre de caso"],
            ["Purga de idempotencia", "Job de mantenimiento", "Diaria", "Elimina claves vencidas"],
            ["Envío de correo", "Síncrono tras la notificación", "Por notificación", "Entrega SMTP/API"],
        ],
        widths=[4.4, 6.2, 3.6, 3.3],
        font=8.0,
    ),
    h3("6.4.2. Población de las tablas"),
    p(
        "La población inicial se realiza en un orden que respeta las dependencias "
        "referenciales. Las tablas maestras se cargan antes que las transaccionales y las "
        "de soporte después."
    ),
    num(
        "countries: RU y CU, con códigos ISO y prefijos telefónicos.",
        "currencies: RUB, CUP, USD y EUR, con dos unidades menores.",
        "payment_methods y funding_payment_methods: catálogo de desembolso y de fondeo.",
        "platform_funding_accounts: cuentas de recepción con máscara y método asociado.",
        "ledger_accounts: plan contable mínimo de doble partida.",
        "platform_settings: parámetros operativos, de precios, de seguridad y de apariencia.",
        "bank_connections: conexión sandbox del simulador en RUB.",
        "Datos transaccionales: usuarios, perfiles, beneficiarios, cotizaciones y remesas.",
    ),
    tbl(
        ["Tabla poblada", "Origen", "Volumen inicial", "Naturaleza"],
        [
            ["countries", "Semilla de migración", "2 filas", "Estática"],
            ["currencies", "Semilla de migración", "4 filas", "Estática"],
            ["payment_methods", "Semilla de migración", "5 filas", "Cuasiestática"],
            ["funding_payment_methods", "Semilla de migración", "6 filas", "Cuasiestática"],
            ["platform_funding_accounts", "Semilla y administración", "5 filas", "Cuasiestática"],
            ["ledger_accounts", "Semilla de migración", "6 filas", "Estática"],
            ["platform_settings", "Semilla de migración", "12 filas", "Dinámica"],
            ["exchange_rates", "ETL programado", "51 filas y creciendo", "Series temporales"],
            ["users / user_profiles", "Registro", "8 filas", "Transaccional"],
            ["beneficiaries", "Alta del cliente", "9 filas", "Transaccional"],
            ["remittances / quotes", "Operación", "8 / 12 filas", "Transaccional"],
            ["deposit_requests", "Fondeo", "7 filas", "Transaccional"],
            ["notifications", "Eventos", "13 filas", "Transaccional"],
            ["audit_logs", "Auditoría", "131 filas", "Append-only"],
        ],
        widths=[5.2, 4.4, 3.6, 4.3],
        font=8.0,
    ),
])

# ---------------------------------------------------------------- 6.5
B([
    h2("6.5. Consultas en términos de SQL"),
    p(
        "Se presentan consultas ejecutables sobre el esquema real. Todas utilizan "
        "parámetros vinculados para evitar inyección y emplean índices existentes."
    ),
    lead("S1. Remesas de un usuario con su orden de pago"),
    code(
        "SELECT r.reference, r.status, r.send_amount, r.send_currency,\n"
        "       r.receive_amount, r.receive_currency, r.created_at,\n"
        "       d.payment_reference, d.status AS deposit_status\n"
        "FROM remittances r\n"
        "LEFT JOIN deposit_requests d ON d.remittance_id = r.id\n"
        "WHERE r.sender_user_id = :user_id\n"
        "ORDER BY r.created_at DESC\n"
        "LIMIT 50;"
    ),
    lead("S2. Remesas pendientes y su vencimiento"),
    code(
        "SELECT r.reference, r.created_at,\n"
        "       r.created_at + INTERVAL '6 hours' AS expires_at,\n"
        "       EXTRACT(EPOCH FROM (r.created_at + INTERVAL '6 hours' - NOW())) / 60 AS minutes_left\n"
        "FROM remittances r\n"
        "WHERE r.status = 'awaiting_payment'\n"
        "ORDER BY r.created_at;"
    ),
    lead("S3. Cancelaciones por expiración de la ventana"),
    code(
        "SELECT r.reference, r.cancelled_at, r.failure_reason_code, u.email\n"
        "FROM remittances r\n"
        "JOIN users u ON u.id = r.sender_user_id\n"
        "WHERE r.status = 'cancelled'\n"
        "  AND r.failure_reason_code = 'payment_window_expired'\n"
        "ORDER BY r.cancelled_at DESC;"
    ),
    lead("S4. Totales por corredor y mes"),
    code(
        "SELECT source_country_id, destination_country_id,\n"
        "       date_trunc('month', created_at) AS month,\n"
        "       COUNT(*)                        AS operations,\n"
        "       SUM(send_amount)                AS total_sent,\n"
        "       AVG(fee_amount)                 AS average_fee\n"
        "FROM remittances\n"
        "WHERE status <> 'cancelled'\n"
        "GROUP BY 1, 2, 3\n"
        "ORDER BY 3 DESC;"
    ),
    lead("S5. Tasa vigente y su historial"),
    code(
        "-- Tasa vigente\n"
        "SELECT base_currency, quote_currency, rate, source, valid_from\n"
        "FROM exchange_rates\n"
        "WHERE base_currency = 'RUB' AND quote_currency = 'CUP'\n"
        "  AND (valid_until IS NULL OR valid_until > CURRENT_TIMESTAMP)\n"
        "ORDER BY valid_from DESC\n"
        "LIMIT 1;\n"
        "\n"
        "-- Historial diario\n"
        "SELECT date_trunc('day', valid_from) AS day, AVG(rate) AS average_rate\n"
        "FROM exchange_rates\n"
        "WHERE base_currency = 'RUB' AND quote_currency = 'CUP'\n"
        "GROUP BY 1\n"
        "ORDER BY 1 DESC\n"
        "LIMIT 30;"
    ),
    lead("S6. Notificaciones no leídas"),
    code(
        "SELECT n.public_id, n.type, n.title, n.created_at\n"
        "FROM notifications n\n"
        "WHERE n.user_id = :user_id AND n.is_read = FALSE\n"
        "ORDER BY n.created_at DESC\n"
        "LIMIT 20;\n"
        "\n"
        "SELECT COUNT(*) AS unread_count\n"
        "FROM notifications\n"
        "WHERE user_id = :user_id AND is_read = FALSE;"
    ),
    lead("S7. Límite diario por usuario"),
    code(
        "SELECT COALESCE(SUM(send_amount), 0) AS daily_total\n"
        "FROM remittances\n"
        "WHERE sender_user_id = :user_id\n"
        "  AND status <> 'cancelled'\n"
        "  AND created_at >= CURRENT_TIMESTAMP - INTERVAL '24 hours';"
    ),
    lead("S8. Expedientes KYC pendientes"),
    code(
        "SELECT k.public_id, u.email, k.submitted_at,\n"
        "       CURRENT_TIMESTAMP - k.submitted_at AS age\n"
        "FROM kyc_cases k\n"
        "JOIN users u ON u.id = k.user_id\n"
        "WHERE k.status = 'submitted'\n"
        "ORDER BY k.submitted_at;"
    ),
    lead("S9. Historial de estados de una remesa"),
    code(
        "SELECT e.from_status, e.to_status, e.reason, e.created_at,\n"
        "       COALESCE(u.email, 'sistema') AS actor\n"
        "FROM remittance_state_events e\n"
        "JOIN remittances r ON r.id = e.remittance_id\n"
        "LEFT JOIN users u ON u.id = e.actor_user_id\n"
        "WHERE r.reference = :reference\n"
        "ORDER BY e.created_at;"
    ),
    lead("S10. Depósitos confirmados sin conciliación"),
    code(
        "SELECT d.payment_reference, d.expected_amount, d.confirmed_at\n"
        "FROM deposit_requests d\n"
        "LEFT JOIN reconciliation_cases c ON c.deposit_request_id = d.id\n"
        "WHERE d.status = 'confirmed' AND c.id IS NULL\n"
        "ORDER BY d.confirmed_at;"
    ),
    lead("S11. Panel de indicadores por estado"),
    code(
        "SELECT status,\n"
        "       COUNT(*)         AS operations,\n"
        "       SUM(send_amount) AS volume,\n"
        "       AVG(send_amount) AS average_ticket\n"
        "FROM remittances\n"
        "GROUP BY status\n"
        "ORDER BY operations DESC;"
    ),
    lead("S12. Auditoría de acciones administrativas"),
    code(
        "SELECT a.actor_user_id, a.action, a.entity_type, a.entity_id,\n"
        "       a.ip_address, a.created_at\n"
        "FROM audit_logs a\n"
        "WHERE a.created_at >= CURRENT_TIMESTAMP - INTERVAL '7 days'\n"
        "ORDER BY a.created_at DESC\n"
        "LIMIT 100;"
    ),
])

# ---------------------------------------------------------------- 6.6
B([
    h2("6.6. Estimación del tamaño de la base de datos y de cada uno de los archivos"),
    p(
        "La medición se realizó sobre el entorno de producción en noviembre de 2026 con "
        "pg_total_relation_size, que incluye la tabla, sus índices y los datos TOAST. El "
        "volumen actual es el de un entorno de validación, no el de operación plena."
    ),
    lead("Tamaño medido por relación"),
    tbl(
        ["Relación", "Filas", "Tamaño total", "Comentario"],
        [
            ["audit_logs", "131", "2 048 kB", "Mayor consumo por payloads JSON"],
            ["deposit_requests", "7", "160 kB", "Índices y JSON de cuenta"],
            ["users", "8", "128 kB", "Tres índices únicos"],
            ["idempotency_keys", "45", "128 kB", "Respuestas almacenadas"],
            ["notifications", "13", "112 kB", "Índice por usuario y lectura"],
            ["kyc_cases", "2", "112 kB", "Índices y revisión"],
            ["remittances", "8", "112 kB", "Índices por remitente y estado"],
            ["funding_payment_methods", "6", "96 kB", "Catálogo"],
            ["remittance_quotes", "12", "88 kB", "Índices de usuario"],
            ["beneficiaries", "9", "64 kB", "Índices por remitente"],
            ["bank_connections", "1", "64 kB", "Configuración JSON"],
            ["kyc_documents", "6", "64 kB", "Metadatos; archivos fuera de la base"],
            ["countries", "2", "56 kB", "Catálogo"],
            ["exchange_rates", "51", "56 kB", "Series de tasas"],
            ["ledger_accounts", "6", "56 kB", "Plan contable"],
            ["remittance_state_events", "16", "48 kB", "Historial"],
            ["user_consents", "16", "48 kB", "Consentimientos"],
            ["Resto (22 relaciones)", "—", "≈ 720 kB", "Estructuras vacías o de bajo volumen"],
        ],
        widths=[5.0, 2.2, 3.4, 6.9],
        font=8.0,
        center=(1, 2),
    ),
    kpi([
        ("4,3 MB", "datos e índices"),
        ("≈ 45 MB", "clúster completo"),
        ("39", "relaciones"),
        ("21", "migraciones"),
    ]),
    lead("Proyección de crecimiento"),
    p(
        "La proyección aplica un coste medio por fila —incluidos índices y TOAST— a los "
        "volúmenes del apartado 3.3. Los valores son conservadores y suponen que la "
        "auditoría y las notificaciones son las relaciones de mayor crecimiento."
    ),
    tbl(
        ["Relación", "Coste medio/fila", "Año 1", "Año 3"],
        [
            ["remittances", "≈ 900 B", "22 MB", "110 MB"],
            ["remittance_quotes", "≈ 600 B", "43 MB", "216 MB"],
            ["deposit_requests", "≈ 1 400 B", "34 MB", "168 MB"],
            ["remittance_state_events", "≈ 350 B", "42 MB", "210 MB"],
            ["notifications", "≈ 900 B", "54 MB", "270 MB"],
            ["audit_logs", "≈ 1 300 B", "312 MB", "1,6 GB"],
            ["bank_transactions", "≈ 1 000 B", "24 MB", "120 MB"],
            ["ledger_entries", "≈ 400 B", "38 MB", "192 MB"],
            ["kyc_documents (metadatos)", "≈ 700 B", "2 MB", "21 MB"],
            ["exchange_rates", "≈ 300 B", "< 1 MB", "1,4 MB"],
            ["Resto de relaciones", "—", "30 MB", "150 MB"],
        ],
        widths=[5.6, 4.0, 3.4, 3.5],
        font=8.1,
        center=(1, 2, 3),
    ),
    tbl(
        ["Escenario", "Datos e índices", "Con WAL y catálogos", "Volumen de respaldo"],
        [
            ["Actual (validación)", "4,3 MB", "≈ 45 MB", "< 100 MB"],
            ["Año 1 (24 000 remesas)", "≈ 600 MB", "≈ 1,1 GB", "≈ 700 MB comprimido"],
            ["Año 3 (120 000 remesas)", "≈ 3,0 GB", "≈ 5,0 GB", "≈ 3,5 GB comprimido"],
        ],
        widths=[5.2, 3.8, 3.8, 3.7],
        font=8.2,
    ),
    note(
        "Los archivos de documentos KYC no residen en la base de datos: se almacenan "
        "cifrados en un volumen privado. Con 3 000 documentos de 2 MB de media, el volumen "
        "externo requerirá unos 6 GB en el año 1 y 60 GB en el año 3, gobernado por la "
        "política de retención y borrado seguro."
    ),
])

# ---------------------------------------------------------------- 6.7
B([
    h2("6.7. Arquitectura del sistema (composición y estructura de los componentes)"),
    p(
        "La arquitectura sigue el estilo de aplicación web en capas con separación estricta "
        "entre presentación, aplicación, dominio e infraestructura. El despliegue se "
        "realiza con contenedores y un proxy inverso con TLS automático."
    ),
    img(f"architecture_{LANG}.png", "Figura 6.2. Arquitectura de componentes y despliegue.", 16.2),
    lead("Componentes"),
    tbl(
        ["Componente", "Tecnología", "Responsabilidad"],
        [
            ["Frontend", "React 18 + TypeScript + Vite", "Interfaz de página única, temas, i18n y consumo de API"],
            ["Distribución estática", "GitHub Pages + CDN", "Entrega del bundle al navegador con HTTPS gestionado"],
            ["Proxy inverso", "Caddy 2", "TLS automático y publicación del backend en el dominio de API"],
            ["API", "Yii2 sobre PHP 8.3", "Rutas, validación, autorización, dominio y persistencia"],
            ["Dominio", "Clases PHP (state machine, servicios)", "Reglas de negocio e invariantes"],
            ["Base de datos", "PostgreSQL 17", "Persistencia relacional, integridad y consultas"],
            ["Caché", "Redis", "Sesiones, contadores y limitación de tasa"],
            ["Almacén privado", "Volumen cifrado", "Documentos KYC y material sensible"],
            ["Antimalware", "ClamAV", "Escaneo de cargas antes del cifrado"],
            ["Proceso de tasas", "rate-updater", "Actualización periódica de tipos de cambio"],
            ["Proceso de expiración", "remittances/expire", "Cancelación por ventana de pago"],
            ["Correo", "SMTP o API Brevo", "Notificaciones transaccionales"],
            ["CI/CD", "GitHub Actions", "Compilación, publicación del frontend y verificación"],
        ],
        widths=[3.8, 5.2, 7.5],
        font=8.0,
    ),
    lead("Topología de despliegue"),
    bul(
        "API pública en el dominio de producción con certificado TLS y healthcheck en "
        "/health; el frontend se sirve desde GitHub Pages como sitio estático.",
        "Servicios internos —PostgreSQL, Redis, ClamAV y el almacén privado— no se publican "
        "en Internet; PostgreSQL solo escucha en el loopback del servidor para acceso "
        "administrativo mediante túnel SSH.",
        "Red de contenedores aislada; el backend es el único servicio que accede a la base "
        "de datos y al almacén privado.",
        "Secretos inyectados por variables de entorno, con claves diferenciadas para "
        "cookies, datos personales y cifrado de cuentas.",
        "Reinicio automático de servicios y verificación de salud antes de aceptar tráfico.",
    ),
    lead("Capas lógicas"),
    tbl(
        ["Capa", "Contenido", "Regla de dependencia"],
        [
            ["Presentación", "Componentes React, páginas, estilos y clientes de API", "Depende de contratos HTTP, nunca de la base"],
            ["Aplicación", "Controladores, validadores, serializadores", "Orquesta casos de uso"],
            ["Dominio", "Máquina de estados, servicios de remesa, expiración y cumplimiento", "No depende del framework"],
            ["Infraestructura", "Repositorios, correo, notificaciones, cifrado, ClamAV", "Implementa puertos del dominio"],
        ],
        widths=[3.6, 8.0, 4.9],
        font=8.1,
    ),
    call(
        "Estado de producción",
        "La API responde 200 en el healthcheck externo; el backend, el frontend, PostgreSQL, "
        "Redis, Caddy, ClamAV y el proceso de tasas se ejecutan como servicios "
        "contenedorizados. La autenticación federada OIDC permanece diferida y el entorno "
        "opera en modo de desarrollo controlado, tal como se documenta en el apartado 1.1.",
    ),
])

# ---------------------------------------------------------------- 6.8
B([
    h2("6.8. Informes del sistema"),
    p(
        "El sistema produce informes operativos, financieros y de cumplimiento. Se "
        "clasifican por destinatario, periodicidad y formato. Todos los informes respetan "
        "el principio de mínimo privilegio: el cliente solo accede a sus datos y el "
        "administrador a los agregados y a los registros auditables."
    ),
    tbl(
        ["Informe", "Contenido", "Destinatario", "Periodicidad", "Formato"],
        [
            ["Panel ejecutivo", "Operaciones por estado, volumen, ticket medio y evolución", "Administración", "Tiempo real", "Pantalla"],
            ["Historial de tasas", "Serie RUB/CUP con fuente y vigencia", "Cliente y administración", "Bajo demanda", "Pantalla y gráfico"],
            ["Estado de remesas", "Listado filtrable con estado, importe y fecha", "Cliente", "Bajo demanda", "Pantalla"],
            ["Órdenes de pago pendientes", "Referencia, importe, vencimiento y usuario", "Operación", "Tiempo real", "Pantalla"],
            ["Cancelaciones por expiración", "Remesas canceladas por ventana con motivo y fecha", "Operación y auditoría", "Diaria", "Pantalla y consulta"],
            ["Expedientes KYC", "Pendientes, aprobados y rechazados con antigüedad", "Cumplimiento", "Diaria", "Pantalla"],
            ["Conciliación", "Depósitos confirmados sin caso y casos abiertos", "Tesorería", "Diaria", "Pantalla"],
            ["Auditoría de acciones", "Actor, acción, entidad, IP y fecha", "Auditoría", "Semanal", "Pantalla y exportación"],
            ["Notificaciones emitidas", "Tipo, destinatario, estado de lectura y envío de correo", "Soporte", "Diaria", "Pantalla y log"],
            ["Límites y riesgo", "Consumo diario por usuario y alertas de umbral", "Cumplimiento", "Diaria", "Consulta"],
        ],
        widths=[4.0, 5.6, 3.2, 2.4, 2.3],
        font=7.8,
    ),
    lead("Definición de los indicadores principales"),
    tbl(
        ["Indicador", "Fórmula", "Interpretación"],
        [
            ["Volumen remesado", "Σ send_amount de remesas no canceladas", "Magnitud del negocio"],
            ["Ticket medio", "Volumen / número de operaciones", "Perfil del cliente"],
            ["Tasa de cancelación", "Canceladas / total creado", "Calidad del embudo de fondeo"],
            ["Tiempo medio hasta el depósito", "AVG(confirmed_at − created_at)", "Eficiencia del fondeo"],
            ["Tasa de aprobación KYC", "Aprobados / revisados", "Fricción de incorporación"],
            ["Depósitos sin conciliar", "Confirmados sin caso", "Riesgo operativo"],
            ["Notificaciones no leídas", "No leídas / emitidas", "Eficacia de la comunicación"],
        ],
        widths=[4.6, 6.4, 5.5],
        font=8.1,
    ),
    lead("Criterios de calidad de los informes"),
    bul(
        "Consistencia: todo informe se calcula sobre la misma definición de estado y de "
        "volumen; las remesas canceladas se excluyen del volumen salvo indicación expresa.",
        "Trazabilidad: cada cifra debe poder reproducirse mediante una consulta SQL "
        "documentada en el apartado 6.5.",
        "Actualidad: los paneles operativos se actualizan en tiempo real; los informes "
        "históricos se consolidan diariamente.",
        "Seguridad: el acceso a informes agregados requiere rol administrativo; los "
        "informes personales filtran por propietario.",
        "Exportación: los listados admiten exportación tabular para su incorporación a "
        "herramientas de análisis, preservando la codificación UTF-8.",
    ),
    call(
        "Conclusión del informe",
        "SEDERG_PAY dispone de un modelo de datos normalizado, integridad declarativa, "
        "procesos ETL reproducibles, consultas auditables y una arquitectura desplegada y "
        "monitorizada. Su operación con clientes reales exige completar la confirmación "
        "bancaria efectiva, la federación de identidad, la rotación de secretos, las copias "
        "cifradas con prueba de restauración y la validación regulatoria en Rusia y Cuba. "
        "El diseño presentado constituye la base técnica verificable sobre la que deben "
        "ejecutarse esas etapas.",
    ),
])
