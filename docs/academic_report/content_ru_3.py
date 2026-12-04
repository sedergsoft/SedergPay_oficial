# -*- coding: utf-8 -*-
"""Содержание академического отчёта — русский язык, главы 5 и 6."""
from __future__ import annotations

from blocks import bul, call, code, h1, h2, h3, img, kpi, lead, note, num, p, spacer, tbl

LANG = "ru"

BLOCKS = []
B = BLOCKS.extend


# ===========================================================================
# ГЛАВА 5 — ЛОГИЧЕСКОЕ ПРОЕКТИРОВАНИЕ
# ===========================================================================
B([
    h1("5. ЛОГИЧЕСКОЕ ПРОЕКТИРОВАНИЕ"),
    p(
        "Логическое проектирование переводит концептуальную модель в совокупность "
        "отношений с ключами, зависимостями и декларативной целостностью, пока ещё "
        "независимую от движка. Представляются логическая схема, схемы отношений, "
        "реляционная нотация и запросы в реляционной алгебре."
    ),
])

# ---------------------------------------------------------------- 5.1
B([
    h2("5.1. Диаграмма «сущность–связь» базы данных (ERWin Logical)"),
    p(
        "В логической нотации каждая сущность превращается в отношение, каждый "
        "идентификатор — в первичный ключ, а каждая связь — во внешний ключ. Рисунок 5.1 "
        "представляет логическую диаграмму ERWin (ядро с PK/FK); следующая таблица сохраняет "
        "полное текстовое представление отношений модели."
    ),
    img(f"er_logical_{LANG}.png", "Рисунок 5.1. Логическая диаграмма сущность–связь (ERWin Logical).", 16.3),
    tbl(
        ["Отношение", "Основные атрибуты", "Первичный ключ", "Внешние ключи"],
        [
            ["countries", "iso2, iso3, name, phone_code, is_active, created_at", "id", "—"],
            ["currencies", "code, name, minor_units, is_active", "code", "—"],
            ["users", "public_id, email, phone_e164, password_hash, status, role, preferred_language, country_id, подтверждения, 2FA, deleted_at", "id", "country_id → countries"],
            ["user_profiles", "user_id, first_name, last_name, middle_name, date_of_birth, residence_country_id, address_line, city, postal_code, nationality_country_id", "user_id", "user_id → users; residence_country_id → countries"],
            ["beneficiaries", "public_id, sender_user_id, country_id, имена, контакты, payout_method_code, payout_account_token, last4, status", "id", "sender_user_id → users; country_id → countries"],
            ["payment_methods", "code, name, country_id, direction, requires_bank_account, is_active, configuration", "code", "country_id → countries"],
            ["exchange_rates", "base_currency, quote_currency, rate, source, valid_from, valid_until, created_by_user_id", "id", "валюты; created_by_user_id → users"],
            ["remittance_quotes", "public_id, user_id, страны, send_amount, receive_amount, exchange_rate, fee_amount, total_debit_amount, payout_method_code, fee_mode, status, expires_at", "id", "user_id, страны, валюты"],
            ["remittances", "public_id, reference, sender_user_id, beneficiary_id, quote_id, direction, страны, суммы, курс, комиссия, status, compliance_status, paid_at, completed_at, cancelled_at, failure_reason_code, metadata", "id", "sender_user_id, beneficiary_id, quote_id, страны, валюты"],
            ["compliance_checks", "remittance_id, check_type, provider, status, risk_score, external_reference, summary, checked_at", "id", "remittance_id → remittances"],
            ["bank_connections", "bank_code, connection_name, environment, account_token, account_mask, account_currency, country_id, integration_mode, status", "id", "country_id → countries"],
            ["deposit_requests", "public_id, remittance_id, bank_connection_id, expected_amount, currency_code, payment_reference, payer_name, status, expires_at, matched_transaction_id, confirmed_at, funding_account_id, qr_payload, provider_payment_id", "id", "remittance_id, bank_connection_id, matched_transaction_id, funding_account_id"],
            ["bank_webhook_events", "bank_connection_id, provider_event_id, event_type, signature_valid, payload, processing_status, attempts, error", "id", "bank_connection_id"],
            ["bank_transactions", "bank_connection_id, provider_transaction_id, transaction_type, amount, currency_code, counterparty, masked_account, reference, value_date, provider_status, payload, source", "id", "bank_connection_id, currency_code"],
            ["reconciliation_cases", "bank_transaction_id, deposit_request_id, remittance_id, case_type, status, match_score, resolution_code, resolved_by_user_id", "id", "операция, депозит, перевод, пользователь"],
            ["wallets", "user_id, wallet_type, currency_code, status", "id", "user_id, currency_code"],
            ["wallet_ledger_entries", "wallet_id, remittance_id, bank_transaction_id, entry_type, direction, amount, currency_code, idempotency_key", "id", "кошелёк, перевод, операция, валюта"],
            ["payout_orders", "public_id, remittance_id, beneficiary_id, payout_method_code, provider, amount, currency_code, status, provider_reference", "id", "перевод, получатель, метод, валюта"],
            ["payout_attempts", "payout_order_id, attempt_no, provider_request_id, status, request_payload, response_payload, error", "id", "payout_order_id"],
            ["bank_sync_cursors", "bank_connection_id, stream_name, cursor, last_synced_at, status", "id", "bank_connection_id"],
            ["idempotency_keys", "scope, idempotency_key, request_hash, response_code, response_body, resource_type, resource_id, expires_at", "id", "—"],
            ["audit_logs", "actor_user_id, action, entity_type, entity_id, ip_address, user_agent, correlation_id, before_data, after_data", "id", "actor_user_id → users"],
            ["remittance_state_events", "remittance_id, from_status, to_status, actor_user_id, reason, correlation_id", "id", "перевод, действующее лицо"],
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
        "Некоторые повторяющиеся атрибуты сокращены для сохранения читаемости таблицы. "
        "Полный словарь, столбец за столбцом, находится в backend/docs/modelo_fisico.md и "
        "в версионируемых миграциях."
    ),
])

# ---------------------------------------------------------------- 5.2
B([
    h2("5.2. Схемы отношений базы данных (ERWin Physical)"),
    p(
        "Ниже детализируются наиболее критичные отношения с типом данных, допустимостью "
        "NULL и значением по умолчанию в том виде, в каком они существуют в PostgreSQL 17. "
        "Рисунок 5.2 обобщает физическую схему ядра; следующие таблицы сохраняют текстовую детализацию."
    ),
    img(f"er_physical_{LANG}.png", "Рисунок 5.2. Физическая схема основных отношений (ERWin Physical).", 16.3),
    lead("Отношение users"),
    tbl(
        ["Столбец", "Тип", "NULL", "По умолчанию", "Ключ"],
        [
            ["id", "BIGSERIAL", "Нет", "последовательность", "PK"],
            ["public_id", "CHAR(36)", "Нет", "—", "UQ"],
            ["email", "VARCHAR(190)", "Да", "NULL", "UQ"],
            ["phone_e164", "VARCHAR(20)", "Да", "NULL", "UQ"],
            ["password_hash", "VARCHAR(255)", "Нет", "—", ""],
            ["status", "VARCHAR(20)", "Нет", "'pending'", ""],
            ["role", "VARCHAR(20)", "Нет", "'customer'", ""],
            ["preferred_language", "VARCHAR(10)", "Нет", "'es'", ""],
            ["country_id", "SMALLINT", "Да", "NULL", "FK"],
            ["email_verified_at", "TIMESTAMP", "Да", "NULL", ""],
            ["two_factor_enabled", "BOOLEAN", "Нет", "false", ""],
            ["two_factor_secret", "VARCHAR(255)", "Да", "NULL", ""],
            ["last_login_at", "TIMESTAMP", "Да", "NULL", ""],
            ["created_at / updated_at", "TIMESTAMP", "Нет", "CURRENT_TIMESTAMP", ""],
            ["deleted_at", "TIMESTAMP", "Да", "NULL", ""],
        ],
        widths=[4.6, 4.2, 1.8, 4.2, 1.7],
        font=7.9,
        center=(2, 4),
    ),
    lead("Отношение remittances"),
    tbl(
        ["Столбец", "Тип", "NULL", "Ключ / ограничение"],
        [
            ["id", "BIGSERIAL", "Нет", "PK"],
            ["public_id", "CHAR(36)", "Нет", "UQ"],
            ["reference", "VARCHAR(40)", "Нет", "UQ"],
            ["sender_user_id", "BIGINT", "Нет", "FK → users"],
            ["beneficiary_id", "BIGINT", "Нет", "FK → beneficiaries"],
            ["quote_id", "BIGINT", "Да", "FK → remittance_quotes"],
            ["direction", "VARCHAR(10)", "Нет", "CHECK inbound/outbound/both"],
            ["source_country_id / destination_country_id", "SMALLINT", "Нет", "FK → countries"],
            ["send_amount / receive_amount", "DECIMAL(20,2)", "Нет", "CHECK > 0"],
            ["send_currency / receive_currency", "CHAR(3)", "Нет", "FK → currencies"],
            ["exchange_rate", "DECIMAL(20,10)", "Нет", "CHECK > 0"],
            ["fee_amount / total_debit_amount", "DECIMAL(20,2)", "Нет", "CHECK ≥ 0"],
            ["status", "VARCHAR(25)", "Нет", "Проверка в домене"],
            ["compliance_status", "VARCHAR(20)", "Нет", "pending/approved/rejected"],
            ["paid_at / completed_at / cancelled_at", "TIMESTAMP", "Да", "—"],
            ["failure_reason_code", "VARCHAR(60)", "Да", "payment_window_expired, …"],
            ["metadata", "JSONB", "Да", "—"],
            ["created_at / updated_at", "TIMESTAMP", "Нет", "CURRENT_TIMESTAMP"],
        ],
        widths=[6.0, 4.0, 2.0, 4.5],
        font=7.9,
        center=(2,),
    ),
    lead("Отношение deposit_requests"),
    tbl(
        ["Столбец", "Тип", "NULL", "Ключ / ограничение"],
        [
            ["id", "BIGSERIAL", "Нет", "PK"],
            ["public_id", "CHAR(36)", "Нет", "UQ"],
            ["remittance_id", "BIGINT", "Нет", "FK → remittances"],
            ["bank_connection_id", "BIGINT", "Нет", "FK → bank_connections"],
            ["expected_amount", "DECIMAL(20,2)", "Нет", "CHECK > 0"],
            ["currency_code", "CHAR(3)", "Нет", "FK → currencies"],
            ["payment_reference", "VARCHAR(80)", "Нет", "UQ"],
            ["payer_name", "VARCHAR(160)", "Да", "—"],
            ["status", "VARCHAR(25)", "Нет", "pending/confirmed/cancelled"],
            ["expires_at", "TIMESTAMP", "Да", "—"],
            ["matched_transaction_id", "BIGINT", "Да", "FK → bank_transactions"],
            ["confirmed_at", "TIMESTAMP", "Да", "—"],
            ["funding_account_id", "BIGINT", "Да", "FK → platform_funding_accounts"],
            ["funding_method_code", "VARCHAR(40)", "Да", "FK → funding_payment_methods"],
            ["account_snapshot", "JSONB", "Да", "Снимок счёта"],
            ["qr_payload / qr_expires_at", "TEXT / TIMESTAMP", "Да", "Динамический QR"],
            ["provider_payment_id", "VARCHAR(160)", "Да", "—"],
        ],
        widths=[6.0, 4.0, 2.0, 4.5],
        font=7.9,
        center=(2,),
    ),
    lead("Отношение notifications"),
    tbl(
        ["Столбец", "Тип", "NULL", "Ключ / ограничение"],
        [
            ["id", "BIGSERIAL", "Нет", "PK"],
            ["public_id", "CHAR(36)", "Нет", "UQ"],
            ["user_id", "BIGINT", "Нет", "FK → users (CASCADE)"],
            ["type", "VARCHAR(64)", "Нет", "Код типа"],
            ["title", "VARCHAR(190)", "Нет", "—"],
            ["body", "TEXT", "Нет", "—"],
            ["data", "JSONB", "Да", "Контекст события"],
            ["is_read", "BOOLEAN", "Нет", "false"],
            ["read_at", "TIMESTAMP", "Да", "—"],
            ["created_at", "TIMESTAMP", "Нет", "CURRENT_TIMESTAMP"],
        ],
        widths=[4.6, 4.6, 1.8, 5.5],
        font=7.9,
        center=(2,),
    ),
    lead("Отношение remittance_state_events"),
    tbl(
        ["Столбец", "Тип", "NULL", "Ключ / ограничение"],
        [
            ["id", "BIGSERIAL", "Нет", "PK"],
            ["remittance_id", "BIGINT", "Нет", "FK → remittances (RESTRICT)"],
            ["from_status", "VARCHAR(25)", "Да", "Исходное состояние"],
            ["to_status", "VARCHAR(25)", "Нет", "Целевое состояние"],
            ["actor_user_id", "BIGINT", "Да", "FK → users"],
            ["reason", "VARCHAR(500)", "Нет", "Читаемая причина"],
            ["correlation_id", "VARCHAR(100)", "Да", "Распределённая трассировка"],
            ["created_at", "TIMESTAMP", "Нет", "CURRENT_TIMESTAMP"],
        ],
        widths=[4.6, 4.6, 1.8, 5.5],
        font=7.9,
        center=(2,),
    ),
    p(
        "Остальные отношения — beneficiaries, remittance_quotes, exchange_rates, "
        "compliance_checks, payout_orders, payout_attempts, reconciliation_cases, wallets, "
        "wallet_ledger_entries, ledger_accounts, ledger_transactions, ledger_entries, "
        "audit_logs, idempotency_keys, outbox_messages, platform_settings, "
        "funding_payment_methods, platform_funding_accounts, kyc_cases, kyc_documents, "
        "user_consents, user_auth_challenges, email_verification_tokens и "
        "password_reset_tokens — следуют идентичным соглашениям: внутренний числовой "
        "ключ, публичный идентификатор UUID при экспонировании, суммы DECIMAL, метки "
        "времени UTC и внешние ключи с явной политикой удаления."
    ),
])

# ---------------------------------------------------------------- 5.3
B([
    h2("5.3. Схема реляционной базы данных"),
    p(
        "Схема представлена в реляционной нотации. Первичный ключ помечается PK, внешние "
        "ключи — FK, ограничения уникальности — UQ. Рисунок 5.3 показывает графическое "
        "представление по доменам; следующий блок сохраняет полную текстовую схему."
    ),
    img(f"schema_relational_{LANG}.png", "Рисунок 5.3. Реляционная схема по функциональным доменам.", 16.3),
    code(
        "МАСТЕРА\n"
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
        "ИДЕНТИФИКАЦИЯ\n"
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
        "ОПЕРАЦИИ\n"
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
        "КАЗНАЧЕЙСТВО И БАНК\n"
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
        "КОНТРОЛЬ И УЧЁТ\n"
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
        "ПОДДЕРЖКА\n"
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
    h2("5.4. Схемы основных запросов в реляционной алгебре"),
    p(
        "Наиболее ценные в аналитическом отношении запросы выражаются в реляционной "
        "алгебре. Используются σ для выборки, π для проекции, ⋈ для соединения, ⟕ для "
        "левого внешнего соединения, γ для группировки и агрегирования, ρ для "
        "переименования."
    ),
    lead("Q1. Переводы пользователя с состоянием и суммами"),
    code(
        "π reference, status, send_amount, send_currency, created_at (\n"
        "    σ sender_user_id = u (remittances)\n"
        ")"
    ),
    lead("Q2. Переводы, ожидающие депозита, и их срок"),
    code(
        "π reference, created_at, created_at + 6h ( expires_at ) (\n"
        "    σ status = 'awaiting_payment' (remittances)\n"
        ")"
    ),
    lead("Q3. Переводы с данными получателя"),
    code(
        "remittances ⋈ beneficiary_id = beneficiaries.id beneficiaries\n"
        "π reference, status, send_amount, first_name, last_name, country_id"
    ),
    lead("Q4. Общая сумма и число операций по коридору и месяцу"),
    code(
        "ρ month ← date_trunc('month', created_at) (\n"
        "    γ source_country_id, destination_country_id, month;\n"
        "      COUNT(*) AS operations, SUM(send_amount) AS total, AVG(fee_amount) AS avg_fee (\n"
        "        σ status ≠ 'cancelled' (remittances)\n"
        "    )\n"
        ")"
    ),
    lead("Q5. Действующий курс пары валют"),
    code(
        "π rate, source, valid_from (\n"
        "    σ base_currency = 'RUB' ∧ quote_currency = 'CUP'\n"
        "      ∧ (valid_until IS NULL ∨ valid_until > now()) (exchange_rates)\n"
        ")  упорядочить по valid_from по убыванию, предел 1"
    ),
    lead("Q6. Непрочитанные уведомления пользователя"),
    code(
        "π title, type, created_at (\n"
        "    σ user_id = u ∧ is_read = false (notifications)\n"
        ")"
    ),
    lead("Q7. Накопленная сумма по пользователю за последние 24 часа"),
    code(
        "γ sender_user_id; SUM(send_amount) AS daily_total (\n"
        "    σ status ≠ 'cancelled' ∧ created_at ≥ now() − 24h (remittances)\n"
        ")"
    ),
    lead("Q8. Подтверждённые депозиты без дела сверки"),
    code(
        "π payment_reference, expected_amount, confirmed_at (\n"
        "    ( σ status = 'confirmed' (deposit_requests) )\n"
        "    ⟕ deposit_request_id = id (reconciliation_cases)\n"
        "    σ reconciliation_cases.id IS NULL\n"
        ")"
    ),
    lead("Q9. История состояний перевода"),
    code(
        "π from_status, to_status, reason, created_at (\n"
        "    remittance_state_events ⋈ remittance_id = remittances.id\n"
        "    σ remittances.reference = r (remittances)\n"
        ")"
    ),
    lead("Q10. Дела KYC, ожидающие рассмотрения, с их давностью"),
    code(
        "ρ age ← now() − submitted_at (\n"
        "  π public_id, user_id, submitted_at, age (\n"
        "    kyc_cases ⋈ user_id = users.id users\n"
        "    σ kyc_cases.status = 'submitted' (kyc_cases)\n"
        "  )\n"
        ")"
    ),
    note(
        "Приведённые выражения являются концептуальными схемами; их исполняемый перевод в "
        "SQL с конкретными функциями PostgreSQL представлен в разделе 6.5."
    ),
])


# ===========================================================================
# ГЛАВА 6 — ФИЗИЧЕСКОЕ ПРОЕКТИРОВАНИЕ
# ===========================================================================
B([
    h1("6. ФИЗИЧЕСКОЕ ПРОЕКТИРОВАНИЕ"),
    p(
        "Физическое проектирование материализует логическую схему в PostgreSQL 17: выбор "
        "движка, создание базы, определение таблиц, процессы ETL, SQL-запросы, оценка "
        "размеров, архитектура развёртывания и каталог отчётов."
    ),
])

# ---------------------------------------------------------------- 6.1
B([
    h2("6.1. Обоснование выбора СУБД"),
    p(
        "Рассматривались пять альтернатив. Решение взвешивает транзакционную целостность, "
        "десятичную точность, способность к аналитическим запросам, стоимость и "
        "эксплуатационную зрелость."
    ),
    tbl(
        ["Критерий", "PostgreSQL 17", "MySQL 8", "TiDB", "SQL Server", "MongoDB"],
        [
            ["Полный ACID", "Да", "Да (InnoDB)", "Да (распределённый)", "Да", "Частично"],
            ["Точный DECIMAL", "Да", "Да", "Да", "Да", "Decimal128"],
            ["Индексируемый JSONB", "Да (GIN)", "Да", "Да", "Да", "Изначально"],
            ["Сложные CHECK", "Да", "Да (8.0.16+)", "Да", "Да", "Нет"],
            ["Частичные индексы", "Да", "Нет", "Нет", "Да (фильтруемые)", "Частично"],
            ["Реплики и высокая доступность", "Да", "Да", "Изначально", "Да", "Да"],
            ["Стоимость лицензии", "Нулевая", "Нулевая", "Нулевая", "Высокая", "Нулевая/SSPL"],
            ["Зрелость и сообщество", "Высокая", "Высокая", "Средняя", "Высокая", "Высокая"],
            ["Соответствие домену", "Очень высокая", "Высокая", "Средняя", "Высокая", "Низкая"],
        ],
        widths=[4.0, 3.0, 2.6, 2.4, 2.6, 2.4],
        font=7.8,
        center=(1, 2, 3, 4, 5),
    ),
    p(
        "PostgreSQL 17 выбирается благодаря соблюдению ACID без специальных настроек, типу "
        "NUMERIC произвольной точности, ограничениям CHECK и внешним ключам с политиками "
        "удаления, частичным индексам — полезным для запросов о незавершённых операциях — "
        "и поддержке JSONB с индексами GIN для банковских payload. Отсутствие лицензионных "
        "платежей и доступность официального образа в контейнерах снижают совокупную "
        "стоимость владения."
    ),
    call(
        "Замечание о TiDB",
        "Репозиторий сохраняет план развёртывания, совместимый с TiDB и GitHub Pages. "
        "Текущая реализация использует PostgreSQL 17; схема избегает исключительных "
        "конструкций, которые сделали бы переносимость неразумной, а слой доступа к данным "
        "регистрирует совместимую схему для PostgreSQL.",
    ),
])

# ---------------------------------------------------------------- 6.2
B([
    h2("6.2. Создание базы данных"),
    p(
        "База создаётся с кодировкой UTF-8 и детерминированной локалью. Пользователь "
        "приложения не является суперпользователем и работает в единственной схеме. "
        "Учётные данные внедряются через переменные окружения и никогда не версионируются."
    ),
    code(
        "-- 1. База данных и кодировка\n"
        "CREATE DATABASE sederg_pay\n"
        "    WITH ENCODING 'UTF8'\n"
        "         LC_COLLATE 'C'\n"
        "         LC_CTYPE 'C'\n"
        "         TEMPLATE template0;\n"
        "\n"
        "-- 2. Роль приложения с минимальными привилегиями\n"
        "CREATE ROLE sederg_app LOGIN PASSWORD :'app_password';\n"
        "GRANT CONNECT ON DATABASE sederg_pay TO sederg_app;\n"
        "GRANT USAGE ON SCHEMA public TO sederg_app;\n"
        "ALTER DEFAULT PRIVILEGES IN SCHEMA public\n"
        "    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO sederg_app;\n"
        "ALTER DEFAULT PRIVILEGES IN SCHEMA public\n"
        "    GRANT USAGE, SELECT ON SEQUENCES TO sederg_app;\n"
        "\n"
        "-- 3. Часовой пояс сессии\n"
        "SET TIME ZONE 'UTC';\n"
        "\n"
        "-- 4. Применение миграций (Yii2)\n"
        "-- php yii migrate --migrationPath=@app/migrations\n"
        "-- php yii migrate/history --migrationPath=@app/migrations"
    ),
    tbl(
        ["Элемент", "Значение", "Примечание"],
        [
            ["Движок", "PostgreSQL 17", "Образ postgres:17-alpine"],
            ["База данных", "sederg_pay", "Одна база на среду"],
            ["Кодировка", "UTF8", "Поддержка кириллицы и диакритики"],
            ["Сортировка", "C", "Детерминированные сравнения"],
            ["Часовой пояс", "UTC", "Единообразные вычисления"],
            ["Пользователь приложения", "sederg_app", "Без прав суперпользователя"],
            ["Миграции", "21 применена", "Версионируются в backend/migrations"],
            ["Отношения", "39", "Включая вспомогательные и служебные таблицы"],
        ],
        widths=[4.4, 4.0, 8.1],
        font=8.2,
        first_bold=True,
    ),
])

# ---------------------------------------------------------------- 6.3
B([
    h2("6.3. Создание таблиц"),
    p(
        "Воспроизводится DDL ядровых таблиц. Определения соблюдают именование, типы и "
        "ограничения, описанные в главе 5, и эквивалентны миграциям, применённым в "
        "промышленной эксплуатации."
    ),
    lead("Каталоги"),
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
    lead("Идентификация"),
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
    lead("Операции"),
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
    lead("Депозиты и уведомления"),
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
        "Полный набор составляет 39 отношений. Помимо воспроизведённых, он включает "
        "beneficiaries, remittance_quotes, exchange_rates, compliance_checks, "
        "bank_connections, bank_transactions, bank_webhook_events, bank_sync_cursors, "
        "reconciliation_cases, wallets, wallet_ledger_entries, payout_orders, "
        "payout_attempts, idempotency_keys, audit_logs, user_consents, "
        "remittance_state_events, ledger_accounts, ledger_transactions, ledger_entries, "
        "outbox_messages, kyc_cases, kyc_documents, user_profiles, platform_settings, "
        "funding_payment_methods, platform_funding_accounts, user_auth_challenges, "
        "email_verification_tokens, password_reset_tokens, payment_methods, countries, "
        "currencies и служебную таблицу миграций."
    ),
])

# ---------------------------------------------------------------- 6.4
B([
    h2("6.4. Процессы ETL загрузки базы данных"),
    p(
        "Платформа различает два режима загрузки: начальную пакетную загрузку, выполняемую "
        "миграциями и сидами, и непрерывную инкрементальную загрузку, питаемую вебхуками, "
        "плановыми запросами и действиями пользователей."
    ),
    h3("6.4.1. Проектирование процессов ETL"),
    img(f"etl_{LANG}.png", "Рисунок 6.1. Проектирование процесса ETL в SEDERG_PAY.", 16.2),
    tbl(
        ["Этап", "Входы", "Преобразования", "Выходы"],
        [
            ["Извлечение", "BCC (официальный курс), ЦБ РФ (резерв), webhook провайдера, ручной ввод", "HTTP-чтение, проверка подписи, нормализация полей", "Сырые записи в памяти"],
            ["Преобразование", "Сырые записи", "Приведение типов, ISO-4217, дедупликация по ключу, расчёт комиссии и итога", "Проверенные сущности"],
            ["Загрузка", "Проверенные сущности", "Идемпотентная вставка, обновление срока действия, оптимистическая блокировка", "exchange_rates, bank_transactions, deposit_requests"],
            ["Постобработка", "Загруженные строки", "Сверка, смена состояния, уведомление и аудит", "remittance_state_events, notifications, audit_logs"],
        ],
        widths=[2.8, 4.6, 6.0, 4.1],
        font=7.9,
    ),
    lead("Правила надёжности"),
    bul(
        "Идемпотентность: каждая инкрементальная загрузка идентифицируется уникальным "
        "ключом (bank_connection_id, provider_event_id) либо (scope, idempotency_key); "
        "повтор не дублирует эффект.",
        "Порядок и атомарность: подтверждение депозита, переход перевода и бухгалтерские "
        "записи выполняются в одной транзакции.",
        "Повторы: неудачные события сохраняются со счётчиком попыток и ошибкой; плановый "
        "процесс повторяет их с экспоненциальной задержкой.",
        "Отказ с закрытым состоянием: если проверка подписи или антивирусное сканирование "
        "не могут быть выполнены, загрузка отклоняется.",
        "Прослеживаемость: каждый пакет регистрирует время начала и окончания, число "
        "прочитанных, вставленных, обновлённых и отклонённых строк.",
        "Разделение ответственности: извлечение не пишет в бизнес-таблицы; это делает "
        "только этап загрузки.",
    ),
    lead("Планирование процессов"),
    tbl(
        ["Процесс", "Команда / триггер", "Частота", "Эффект"],
        [
            ["Обновление курсов", "php yii rates/update", "Каждые 6 ч (сервис rate-updater)", "Новая строка в exchange_rates"],
            ["Истечение переводов", "php yii remittances/expire", "Каждые 10 мин (cron)", "Отмена и уведомление"],
            ["Миграции и сиды", "php yii migrate", "При развёртывании", "Каталоги и схема"],
            ["Подтверждение депозита", "POST /deposits/{id}/simulate-confirmation или webhook", "По событию", "Состояние и записи"],
            ["Сверка", "POST /remittances/{id}/reconcile", "По событию или вручную", "Закрытие дела"],
            ["Очистка идемпотентности", "Задание обслуживания", "Ежедневно", "Удаление истёкших ключей"],
            ["Отправка почты", "Синхронно после уведомления", "По уведомлению", "Доставка SMTP/API"],
        ],
        widths=[4.4, 6.2, 3.6, 3.3],
        font=8.0,
    ),
    h3("6.4.2. Наполнение таблиц"),
    p(
        "Начальное наполнение выполняется в порядке, соблюдающем ссылочные зависимости. "
        "Мастер-таблицы загружаются раньше транзакционных, а вспомогательные — после."
    ),
    num(
        "countries: RU и CU с кодами ISO и телефонными префиксами.",
        "currencies: RUB, CUP, USD и EUR с двумя младшими единицами.",
        "payment_methods и funding_payment_methods: каталог выплаты и фондирования.",
        "platform_funding_accounts: счета получения с маской и связанным методом.",
        "ledger_accounts: минимальный план счетов двойной записи.",
        "platform_settings: операционные параметры, параметры ценообразования, безопасности и оформления.",
        "bank_connections: sandbox-подключение имитатора в RUB.",
        "Транзакционные данные: пользователи, профили, получатели, расчёты и переводы.",
    ),
    tbl(
        ["Наполняемая таблица", "Источник", "Начальный объём", "Характер"],
        [
            ["countries", "Сид миграции", "2 строки", "Статическая"],
            ["currencies", "Сид миграции", "4 строки", "Статическая"],
            ["payment_methods", "Сид миграции", "5 строк", "Условно-статическая"],
            ["funding_payment_methods", "Сид миграции", "6 строк", "Условно-статическая"],
            ["platform_funding_accounts", "Сид и администрирование", "5 строк", "Условно-статическая"],
            ["ledger_accounts", "Сид миграции", "6 строк", "Статическая"],
            ["platform_settings", "Сид миграции", "12 строк", "Динамическая"],
            ["exchange_rates", "Плановый ETL", "51 строка и растёт", "Временные ряды"],
            ["users / user_profiles", "Регистрация", "8 строк", "Транзакционная"],
            ["beneficiaries", "Действия клиента", "9 строк", "Транзакционная"],
            ["remittances / quotes", "Операции", "8 / 12 строк", "Транзакционная"],
            ["deposit_requests", "Фондирование", "7 строк", "Транзакционная"],
            ["notifications", "События", "13 строк", "Транзакционная"],
            ["audit_logs", "Аудит", "131 строка", "Только добавление"],
        ],
        widths=[5.2, 4.4, 3.6, 4.3],
        font=8.0,
    ),
])

# ---------------------------------------------------------------- 6.5
B([
    h2("6.5. Запросы в терминах SQL"),
    p(
        "Приводятся исполняемые запросы по реальной схеме. Все они используют связанные "
        "параметры для предотвращения инъекций и опираются на существующие индексы."
    ),
    lead("S1. Переводы пользователя с платёжным поручением"),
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
    lead("S2. Ожидающие переводы и их срок"),
    code(
        "SELECT r.reference, r.created_at,\n"
        "       r.created_at + INTERVAL '6 hours' AS expires_at,\n"
        "       EXTRACT(EPOCH FROM (r.created_at + INTERVAL '6 hours' - NOW())) / 60 AS minutes_left\n"
        "FROM remittances r\n"
        "WHERE r.status = 'awaiting_payment'\n"
        "ORDER BY r.created_at;"
    ),
    lead("S3. Отмены по истечении окна оплаты"),
    code(
        "SELECT r.reference, r.cancelled_at, r.failure_reason_code, u.email\n"
        "FROM remittances r\n"
        "JOIN users u ON u.id = r.sender_user_id\n"
        "WHERE r.status = 'cancelled'\n"
        "  AND r.failure_reason_code = 'payment_window_expired'\n"
        "ORDER BY r.cancelled_at DESC;"
    ),
    lead("S4. Итоги по коридору и месяцу"),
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
    lead("S5. Действующий курс и его история"),
    code(
        "-- Действующий курс\n"
        "SELECT base_currency, quote_currency, rate, source, valid_from\n"
        "FROM exchange_rates\n"
        "WHERE base_currency = 'RUB' AND quote_currency = 'CUP'\n"
        "  AND (valid_until IS NULL OR valid_until > CURRENT_TIMESTAMP)\n"
        "ORDER BY valid_from DESC\n"
        "LIMIT 1;\n"
        "\n"
        "-- Суточная история\n"
        "SELECT date_trunc('day', valid_from) AS day, AVG(rate) AS average_rate\n"
        "FROM exchange_rates\n"
        "WHERE base_currency = 'RUB' AND quote_currency = 'CUP'\n"
        "GROUP BY 1\n"
        "ORDER BY 1 DESC\n"
        "LIMIT 30;"
    ),
    lead("S6. Непрочитанные уведомления"),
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
    lead("S7. Дневной лимит по пользователю"),
    code(
        "SELECT COALESCE(SUM(send_amount), 0) AS daily_total\n"
        "FROM remittances\n"
        "WHERE sender_user_id = :user_id\n"
        "  AND status <> 'cancelled'\n"
        "  AND created_at >= CURRENT_TIMESTAMP - INTERVAL '24 hours';"
    ),
    lead("S8. Дела KYC, ожидающие рассмотрения"),
    code(
        "SELECT k.public_id, u.email, k.submitted_at,\n"
        "       CURRENT_TIMESTAMP - k.submitted_at AS age\n"
        "FROM kyc_cases k\n"
        "JOIN users u ON u.id = k.user_id\n"
        "WHERE k.status = 'submitted'\n"
        "ORDER BY k.submitted_at;"
    ),
    lead("S9. История состояний перевода"),
    code(
        "SELECT e.from_status, e.to_status, e.reason, e.created_at,\n"
        "       COALESCE(u.email, 'sistema') AS actor\n"
        "FROM remittance_state_events e\n"
        "JOIN remittances r ON r.id = e.remittance_id\n"
        "LEFT JOIN users u ON u.id = e.actor_user_id\n"
        "WHERE r.reference = :reference\n"
        "ORDER BY e.created_at;"
    ),
    lead("S10. Подтверждённые депозиты без сверки"),
    code(
        "SELECT d.payment_reference, d.expected_amount, d.confirmed_at\n"
        "FROM deposit_requests d\n"
        "LEFT JOIN reconciliation_cases c ON c.deposit_request_id = d.id\n"
        "WHERE d.status = 'confirmed' AND c.id IS NULL\n"
        "ORDER BY d.confirmed_at;"
    ),
    lead("S11. Панель показателей по состояниям"),
    code(
        "SELECT status,\n"
        "       COUNT(*)         AS operations,\n"
        "       SUM(send_amount) AS volume,\n"
        "       AVG(send_amount) AS average_ticket\n"
        "FROM remittances\n"
        "GROUP BY status\n"
        "ORDER BY operations DESC;"
    ),
    lead("S12. Аудит административных действий"),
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
    h2("6.6. Оценка размера базы данных и каждого из файлов"),
    p(
        "Измерение выполнено в производственной среде в ноябре 2026 г. посредством "
        "pg_total_relation_size, которая включает таблицу, её индексы и данные TOAST. "
        "Текущий объём соответствует среде валидации, а не полной эксплуатации."
    ),
    lead("Измеренный размер по отношениям"),
    tbl(
        ["Отношение", "Строк", "Общий размер", "Комментарий"],
        [
            ["audit_logs", "131", "2 048 кБ", "Наибольшее потребление из-за JSON-payload"],
            ["deposit_requests", "7", "160 кБ", "Индексы и JSON счёта"],
            ["users", "8", "128 кБ", "Три уникальных индекса"],
            ["idempotency_keys", "45", "128 кБ", "Сохранённые ответы"],
            ["notifications", "13", "112 кБ", "Индекс по пользователю и прочтению"],
            ["kyc_cases", "2", "112 кБ", "Индексы и рассмотрение"],
            ["remittances", "8", "112 кБ", "Индексы по отправителю и состоянию"],
            ["funding_payment_methods", "6", "96 кБ", "Каталог"],
            ["remittance_quotes", "12", "88 кБ", "Индексы пользователя"],
            ["beneficiaries", "9", "64 кБ", "Индексы по отправителю"],
            ["bank_connections", "1", "64 кБ", "Конфигурация JSON"],
            ["kyc_documents", "6", "64 кБ", "Метаданные; файлы вне базы"],
            ["countries", "2", "56 кБ", "Каталог"],
            ["exchange_rates", "51", "56 кБ", "Ряды курсов"],
            ["ledger_accounts", "6", "56 кБ", "План счетов"],
            ["remittance_state_events", "16", "48 кБ", "История"],
            ["user_consents", "16", "48 кБ", "Согласия"],
            ["Остальные (22 отношения)", "—", "≈ 720 кБ", "Пустые или малые структуры"],
        ],
        widths=[5.0, 2.2, 3.4, 6.9],
        font=8.0,
        center=(1, 2),
    ),
    kpi([
        ("4,3 МБ", "данные и индексы"),
        ("≈ 45 МБ", "кластер целиком"),
        ("39", "отношений"),
        ("21", "миграция"),
    ]),
    lead("Прогноз роста"),
    p(
        "Прогноз применяет среднюю стоимость строки — включая индексы и TOAST — к объёмам "
        "раздела 3.3. Значения консервативны и предполагают, что аудит и уведомления "
        "являются наиболее быстрорастущими отношениями."
    ),
    tbl(
        ["Отношение", "Средняя стоимость строки", "Год 1", "Год 3"],
        [
            ["remittances", "≈ 900 Б", "22 МБ", "110 МБ"],
            ["remittance_quotes", "≈ 600 Б", "43 МБ", "216 МБ"],
            ["deposit_requests", "≈ 1 400 Б", "34 МБ", "168 МБ"],
            ["remittance_state_events", "≈ 350 Б", "42 МБ", "210 МБ"],
            ["notifications", "≈ 900 Б", "54 МБ", "270 МБ"],
            ["audit_logs", "≈ 1 300 Б", "312 МБ", "1,6 ГБ"],
            ["bank_transactions", "≈ 1 000 Б", "24 МБ", "120 МБ"],
            ["ledger_entries", "≈ 400 Б", "38 МБ", "192 МБ"],
            ["kyc_documents (метаданные)", "≈ 700 Б", "2 МБ", "21 МБ"],
            ["exchange_rates", "≈ 300 Б", "< 1 МБ", "1,4 МБ"],
            ["Остальные отношения", "—", "30 МБ", "150 МБ"],
        ],
        widths=[5.6, 4.0, 3.4, 3.5],
        font=8.1,
        center=(1, 2, 3),
    ),
    tbl(
        ["Сценарий", "Данные и индексы", "С WAL и каталогами", "Объём резервной копии"],
        [
            ["Текущий (валидация)", "4,3 МБ", "≈ 45 МБ", "< 100 МБ"],
            ["Год 1 (24 000 переводов)", "≈ 600 МБ", "≈ 1,1 ГБ", "≈ 700 МБ в сжатом виде"],
            ["Год 3 (120 000 переводов)", "≈ 3,0 ГБ", "≈ 5,0 ГБ", "≈ 3,5 ГБ в сжатом виде"],
        ],
        widths=[5.2, 3.8, 3.8, 3.7],
        font=8.2,
    ),
    note(
        "Файлы документов KYC не размещаются в базе данных: они хранятся зашифрованными в "
        "приватном томе. При 3 000 документах средним размером 2 МБ внешний том потребует "
        "около 6 ГБ в первый год и 60 ГБ к третьему году, в соответствии с политикой "
        "хранения и безопасного удаления."
    ),
])

# ---------------------------------------------------------------- 6.7
B([
    h2("6.7. Архитектура системы (состав и структура компонентов)"),
    p(
        "Архитектура следует стилю многослойного веб-приложения со строгим разделением "
        "представления, приложения, домена и инфраструктуры. Развёртывание выполняется "
        "контейнерами и обратным прокси с автоматическим TLS."
    ),
    img(f"architecture_{LANG}.png", "Рисунок 6.2. Архитектура компонентов и развёртывания.", 16.2),
    lead("Компоненты"),
    tbl(
        ["Компонент", "Технология", "Ответственность"],
        [
            ["Клиентская часть", "React 18 + TypeScript + Vite", "Одностраничный интерфейс, темы, i18n и потребление API"],
            ["Статическая раздача", "GitHub Pages + CDN", "Доставка бандла в браузер с управляемым HTTPS"],
            ["Обратный прокси", "Caddy 2", "Автоматический TLS и публикация серверной части на домене API"],
            ["API", "Yii2 на PHP 8.3", "Маршруты, валидация, авторизация, домен и персистентность"],
            ["Домен", "Классы PHP (машина состояний, сервисы)", "Бизнес-правила и инварианты"],
            ["База данных", "PostgreSQL 17", "Реляционное хранение, целостность и запросы"],
            ["Кэш", "Redis", "Сессии, счётчики и ограничение частоты"],
            ["Приватное хранилище", "Шифрованный том", "Документы KYC и чувствительные материалы"],
            ["Антивирус", "ClamAV", "Сканирование загрузок до шифрования"],
            ["Процесс курсов", "rate-updater", "Периодическое обновление обменных курсов"],
            ["Процесс истечения", "remittances/expire", "Отмена по окну оплаты"],
            ["Почта", "SMTP или API Brevo", "Транзакционные уведомления"],
            ["CI/CD", "GitHub Actions", "Сборка, публикация клиентской части и проверка"],
        ],
        widths=[3.8, 5.2, 7.5],
        font=8.0,
    ),
    lead("Топология развёртывания"),
    bul(
        "Публичный API на производственном домене с сертификатом TLS и healthcheck на "
        "/health; клиентская часть раздаётся с GitHub Pages как статический сайт.",
        "Внутренние сервисы — PostgreSQL, Redis, ClamAV и приватное хранилище — не "
        "публикуются в интернете; PostgreSQL слушает только loopback сервера для "
        "административного доступа через SSH-туннель.",
        "Изолированная сеть контейнеров; серверная часть — единственный сервис, "
        "обращающийся к базе данных и приватному хранилищу.",
        "Секреты внедряются через переменные окружения с раздельными ключами для cookie, "
        "персональных данных и шифрования счетов.",
        "Автоматический перезапуск сервисов и проверка здоровья до приёма трафика.",
    ),
    lead("Логические слои"),
    tbl(
        ["Слой", "Содержание", "Правило зависимостей"],
        [
            ["Представление", "Компоненты React, страницы, стили и клиенты API", "Зависит от HTTP-контрактов, никогда от базы"],
            ["Приложение", "Контроллеры, валидаторы, сериализаторы", "Оркестрирует варианты использования"],
            ["Домен", "Машина состояний, сервисы перевода, истечения и комплаенса", "Не зависит от фреймворка"],
            ["Инфраструктура", "Репозитории, почта, уведомления, шифрование, ClamAV", "Реализует порты домена"],
        ],
        widths=[3.6, 8.0, 4.9],
        font=8.1,
    ),
    call(
        "Состояние промышленной эксплуатации",
        "API отвечает 200 на внешнем healthcheck; серверная часть, клиентская часть, "
        "PostgreSQL, Redis, Caddy, ClamAV и процесс курсов работают как "
        "контейнеризованные сервисы. Федеративная аутентификация OIDC остаётся отложенной, "
        "а среда работает в режиме контролируемой разработки, как указано в разделе 1.1.",
    ),
])

# ---------------------------------------------------------------- 6.8
B([
    h2("6.8. Отчёты системы"),
    p(
        "Система формирует операционные, финансовые отчёты и отчёты о комплаенсе. Они "
        "классифицируются по адресату, периодичности и формату. Все отчёты соблюдают "
        "принцип минимальных привилегий: клиент имеет доступ только к своим данным, "
        "администратор — к агрегатам и аудируемым записям."
    ),
    tbl(
        ["Отчёт", "Содержание", "Адресат", "Периодичность", "Формат"],
        [
            ["Исполнительная панель", "Операции по состояниям, объём, средний чек и динамика", "Администрация", "Реальное время", "Экран"],
            ["История курсов", "Ряд RUB/CUP с источником и сроком действия", "Клиент и администрация", "По запросу", "Экран и график"],
            ["Состояние переводов", "Фильтруемый список с состоянием, суммой и датой", "Клиент", "По запросу", "Экран"],
            ["Ожидающие платёжные поручения", "Ссылка, сумма, срок и пользователь", "Операции", "Реальное время", "Экран"],
            ["Отмены по истечении", "Переводы, отменённые по окну, с причиной и датой", "Операции и аудит", "Ежедневно", "Экран и запрос"],
            ["Дела KYC", "Ожидающие, одобренные и отклонённые с давностью", "Комплаенс", "Ежедневно", "Экран"],
            ["Сверка", "Подтверждённые депозиты без дела и открытые дела", "Казначейство", "Ежедневно", "Экран"],
            ["Аудит действий", "Действующее лицо, действие, сущность, IP и дата", "Аудит", "Еженедельно", "Экран и экспорт"],
            ["Отправленные уведомления", "Тип, адресат, состояние прочтения и отправки письма", "Поддержка", "Ежедневно", "Экран и журнал"],
            ["Лимиты и риск", "Суточное потребление по пользователю и пороговые оповещения", "Комплаенс", "Ежедневно", "Запрос"],
        ],
        widths=[4.0, 5.6, 3.2, 2.4, 2.3],
        font=7.8,
    ),
    lead("Определение основных показателей"),
    tbl(
        ["Показатель", "Формула", "Интерпретация"],
        [
            ["Объём переводов", "Σ send_amount переводов, не отменённых", "Масштаб бизнеса"],
            ["Средний чек", "Объём / число операций", "Профиль клиента"],
            ["Доля отмен", "Отменённые / всего созданных", "Качество воронки фондирования"],
            ["Среднее время до депозита", "AVG(confirmed_at − created_at)", "Эффективность фондирования"],
            ["Доля одобрений KYC", "Одобренные / рассмотренные", "Трение при подключении"],
            ["Депозиты без сверки", "Подтверждённые без дела", "Операционный риск"],
            ["Непрочитанные уведомления", "Непрочитанные / отправленные", "Эффективность коммуникации"],
        ],
        widths=[4.6, 6.4, 5.5],
        font=8.1,
    ),
    lead("Критерии качества отчётов"),
    bul(
        "Согласованность: каждый отчёт рассчитывается по одному и тому же определению "
        "состояния и объёма; отменённые переводы исключаются из объёма, если не указано "
        "иное.",
        "Прослеживаемость: каждая цифра должна воспроизводиться посредством "
        "документированного SQL-запроса из раздела 6.5.",
        "Актуальность: операционные панели обновляются в реальном времени; исторические "
        "отчёты консолидируются ежедневно.",
        "Безопасность: доступ к агрегированным отчётам требует административной роли; "
        "персональные отчёты фильтруются по владельцу.",
        "Экспорт: списки допускают табличный экспорт для включения в аналитические "
        "инструменты с сохранением кодировки UTF-8.",
    ),
    call(
        "Заключение отчёта",
        "SEDERG_PAY располагает нормализованной моделью данных, декларативной "
        "целостностью, воспроизводимыми процессами ETL, аудируемыми запросами и "
        "развёрнутой и контролируемой архитектурой. Для работы с реальными клиентами "
        "необходимо завершить фактическое банковское подтверждение, федерацию "
        "удостоверений, ротацию секретов, шифрованные резервные копии с испытанием "
        "восстановления и нормативную валидацию в России и на Кубе. Представленное "
        "проектирование является проверяемой технической основой, на которой должны "
        "выполняться эти этапы.",
    ),
])
