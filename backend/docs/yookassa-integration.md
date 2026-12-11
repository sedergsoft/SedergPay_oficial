# Integración con YooKassa (ЮKassa) — análisis para SEDERG_PAY (RUB → CUP)

**Estado:** FASE 0 IMPLEMENTADA EN SANDBOX (rama `feature/yookassa-integration`). Cobros reales requieren contrato, credenciales y activación explícita del método. Complementa `backend/docs/payment-provider-integration-readiness.md` y `backend/docs/tinkoff-integration.md`.

**Fuentes:** [yookassa.ru/developers](https://yookassa.ru/developers) — API v3, pagos, СБП, выплаты, webhooks, tarifas y requisitos de conexión (consultado 2026-11-23).

---

## 1. Qué es YooKassa y qué parte del problema resuelve

YooKassa es la pasarela de pagos de ООО НКО «ЮМани» (licencia del Banco de Rusia № 3510-К). Cobra en **RUB** por tarjeta, СБП (SBP), YuMoney, SberPay, T-Pay y Alfa Pay, y **liquida el dinero a una cuenta bancaria rusa el siguiente día hábil**.

| Pata del negocio | ¿YooKassa la resuelve? |
|---|---|
| Cobro del remitente en Rusia (RUB) | **Sí** — tarjeta, СБП QR, billetera, pay-by-link |
| Pago al beneficiario en Cuba (CUP) | **No** — no opera CUP ni bancos cubanos |
| Pago a beneficiarios en Rusia (RUB) | **Parcial** — «Выплаты» solo a personas físicas y destinos rusos |
| Cuenta de liquidación | Requiere cuenta bancaria rusa de la entidad |
| Licencia de operador de remesas | **No la sustituye** |

**Conclusión de fondo:** YooKassa es un buen **riel de cobro (inbound)**, sobre todo por СБП, pero **no es una solución completa** para remesas RUB → CUP. La pata Cuba sigue necesitando otro proveedor (Enzona, banco cubano, red de corresponsales o efectivo).

---

## 2. Comparativa con las alternativas ya documentadas

| Aspecto | Sber API | Tinkoff Pay (T-Bank) | **YooKassa** |
|---|---|---|---|
| Autenticación | mTLS + OAuth2 | TerminalKey + HMAC-SHA256 | **HTTP Basic** (`shopId:secretKey`) |
| Certificado УЦ ruso | Obligatorio | No | **No** |
| Firma de pagos (ЭП/КЭП) | Obligatoria para РПП | No | **No** |
| Firma de webhooks | mTLS + ГОСТ | HMAC-SHA256 | **Sin firma criptográfica** (IP allowlist + re-consulta) |
| Sandbox | Requiere mTLS | Sí, sin TLS cliente | **Sí, inmediato** (pero sin СБП) |
| СБП C2B | Sí | Sí | **Sí** (servicio aparte del contrato) |
| Выплаты a individuos | РПП complejo | Массовые выплаты | **Sí, solo RF** |
| Documentación | Regular | Buena | **Muy buena, con ejemplos** |
| Requisito legal | ООО/ИП rusa + licencia | ООО/ИП rusa + licencia | **ООО/ИП rusa + licencia** |

**Ventaja técnica:** es la integración más simple de las tres (Basic auth, REST/JSON, sandbox en minutos).
**Desventaja de seguridad:** los webhooks no están firmados; hay que autenticarlos por IP y por re-consulta del pago.

---

## 3. API que usaríamos (v3)

Base: `https://api.yookassa.ru/v3/` — `Content-Type: application/json`, `Authorization: Basic base64(shopId:secretKey)`.

Todo `POST`/`DELETE` exige la cabecera **`Idempotence-Key`** (única, válida 24 h). Es el mismo concepto que ya tenemos en `idempotency_keys`.

| Operación | Endpoint | Uso en SEDERG_PAY |
|---|---|---|
| Crear pago | `POST /v3/payments` | Fondeo RUB (tarjeta redirect o СБП QR) |
| Consultar pago | `GET /v3/payments/{payment_id}` | Verificación del webhook y polling |
| Listar pagos | `GET /v3/payments?created_at_gte=...&status=...` | Conciliación / recuperación de eventos perdidos |
| Crear reembolso | `POST /v3/refunds` | Devolución total o parcial |
| Consultar reembolso | `GET /v3/refunds/{refund_id}` | Conciliación de devoluciones |
| Crear payout | `POST /v3/payouts` | Desembolso a beneficiario en RF (opcional) |
| Consultar payout | `GET /v3/payouts/{payout_id}` | Seguimiento del desembolso |

### 3.1 Crear un pago

```json
{
  "amount": { "value": "10000.00", "currency": "RUB" },
  "capture": true,
  "confirmation": {
    "type": "redirect",
    "return_url": "https://sedergsoft.github.io/SedergPay_oficial/?yookassa_return=1&deposit=<deposit_public_id>"
  },
  "description": "Remesa SEDERG_PAY REM-2026-000123",
  "metadata": {
    "remittance_public_id": "…",
    "deposit_public_id": "…"
  },
  "receipt": {
    "customer": { "email": "…" },
    "items": [ { "description": "Servicio de remesa", "quantity": "1.00", "amount": { "value": "10000.00", "currency": "RUB" }, "vat_code": 1 } ]
  }
}
```

- `confirmation.type`:
  - `redirect` → devuelve `confirmation.confirmation_url` (pagamos con tarjeta/billetera).
  - `qr` → devuelve `confirmation.confirmation_data` (payload del QR de СБП; **lo dibujamos nosotros**, no inventamos el formato).
  - `embedded` → widget de YooKassa (no lo necesitamos).
- `payment_method_data.type = "sbp"` para forzar СБП.
- `capture: true` = cobro inmediato; no usamos captura diferida.
- `metadata` es la clave para casar el webhook con `deposit_requests`, porque el webhook no trae nuestra referencia en otro campo.

### 3.2 Objeto `payment` y estados

```json
{
  "id": "2f1a…",
  "status": "succeeded",
  "paid": true,
  "amount": { "value": "10000.00", "currency": "RUB" },
  "confirmation": { "type": "redirect", "confirmation_url": "…" },
  "payment_method": { "type": "bank_card", "id": "…", "title": "Bank card *4444" },
  "captured_at": "2026-11-23T12:00:00.000Z",
  "created_at": "2026-11-23T11:58:00.000Z",
  "metadata": { "deposit_public_id": "…" },
  "cancellation_details": { "party": "…", "reason": "…" }
}
```

| Estado | Significado | Acción |
|---|---|---|
| `pending` | Esperando acción del pagador | Mostrar QR/redirect; no acreditar |
| `waiting_for_capture` | Autorizado, no cobrado | No aplica (`capture: true`) |
| `succeeded` + `paid: true` | Cobrado | Confirmar depósito + asiento |
| `canceled` | Rechazado/cancelado | Marcar depósito `failed`/`expired` |

**Regla de oro:** solo `succeeded` **y** `paid === true` confirman dinero. Nunca `pending`.

### 3.3 Webhooks

Eventos útiles: `payment.succeeded`, `payment.canceled`, `refund.succeeded`, `payout.succeeded`, `payout.canceled`.

- Se configuran en el panel de la tienda (URL HTTPS pública con certificado válido).
- **No llevan firma criptográfica.** La autenticidad se valida así:
  1. IP de origen dentro de los rangos publicados por YooKassa (`185.71.76.0/27`, `185.71.77.0/27`, `77.75.153.0/25`, `77.75.156.11`, `77.75.156.35`, `77.75.154.128/25`, `2a02:5180::/32`) — aplicado con proxies de confianza, nunca con `X-Forwarded-For` crudo.
  2. `GET /v3/payments/{id}` con nuestras credenciales y comparación de `status`, `amount.value`, `currency` y `metadata.deposit_public_id`.
  3. Persistir el evento antes de responder `200`.
- YooKassa reintenta si no recibe `200`. El procesamiento debe ser **idempotente** y tolerar duplicados y desorden (un `payment.canceled` puede llegar antes que un `succeeded` viejo).
- Backstop obligatorio: job de polling cada pocos minutos para pagos `pending` (los webhooks se pierden).

---

## 4. Mapeo al código actual

### 4.1 Lo que ya sirve

| Componente | Reutilización |
|---|---|
| `DynamicQrProvider` (`src/Infrastructure/Payment/DynamicQrProvider.php`) | **Encaja tal cual** para СБП: `payload` = `confirmation_data`, más `provider_payment_id` y `expires_at` |
| `FundingPaymentProviderFactory` | Añadir `yookassa` como proveedor |
| `deposit_requests.provider_payment_id` (índice único ya existe) | Guardar `payment.id` |
| `deposit_requests.qr_payload` / `qr_expires_at` | Payload y caducidad del QR de СБП |
| `deposit_requests.account_snapshot` | `{shop_id, payment_method, confirmation_type, …}` |
| `bank_transactions` (`ux_bank_tx_provider_id`) | `provider_transaction_id = payment.id`, `raw_payload` completo |
| `bank_webhook_events` | Bandeja de entrada de webhooks y dedup |
| `reconciliation_cases` | Pagos huérfanos, importes que no cuadran, pagos tardíos |
| `payout_orders` / `payout_attempts` | Pata de desembolso a beneficiarios RF |
| `idempotency_keys` | `Idempotence-Key` = `deposit.public_id` (UUID de 36 caracteres) |
| `ledger_transactions` / `ledger_entries` + `DoubleEntryValidator` | Mismo asiento que la simulación |

### 4.2 Brechas detectadas antes de la fase 0

El relevamiento previo confirmó que el backend **no tenía integración bancaria real**:

1. **No existía `WebhookController` ni procesador de eventos.** `bank_webhook_events` se creaba en la migración y nunca se usaba.
2. **La única confirmación de depósito era un endpoint de simulación** (`POST /api/v1/deposits/{id}/simulate-confirmation`) habilitado solo con `SEDERG_AUTH_MODE=development`.
3. **`FundingPaymentProviderFactory` rechazaba todo lo que no fuera `sandbox`** y `FundingController` filtraba `environment='sandbox'` de forma fija.
4. **`production_enabled` era metadata muerta**: ningún código lo leía.
5. **`wallet_ledger_entries` no se usa**; la contabilidad real va por `ledger_transactions` + `ledger_entries`.
6. **No existía interfaz para pagos por redirección**: solo QR.
7. **`bank_webhook_events.signature_valid` no alcanzaba** para autenticación por IP + re-consulta.

La fase 0 (sección 12) cubre las brechas 1, 3 (para YooKassa), 4 (vía `YOOKASSA_ENVIRONMENT`), 6 y 7. La brecha 2 sigue existiendo como vía de simulación, pero ya no es el único camino para YooKassa.

### 4.3 Cambios concretos propuestos

| Archivo | Cambio |
|---|---|
| `src/Infrastructure/Payment/HostedPaymentProvider.php` | Nueva interfaz: `createPayment(amount, currency, reference, returnUrl, metadata): array{confirmation_url, provider_payment_id, expires_at, environment}` |
| `src/Infrastructure/Payment/YooKassaClient.php` | Cliente HTTP (Basic auth, `Idempotence-Key`, timeouts, reintentos acotados, logging sin secretos) |
| `src/Infrastructure/Payment/YooKassaSbpQrProvider.php` | Implementa `DynamicQrProvider` (СБП `qr`) |
| `src/Infrastructure/Payment/YooKassaHostedProvider.php` | Implementa `HostedPaymentProvider` (tarjeta/YooMoney `redirect`) |
| `src/Infrastructure/Payment/YooKassaPayoutProvider.php` | `POST /v3/payouts` + consulta de estado |
| `src/Infrastructure/Payment/FundingPaymentProviderFactory.php` | Añadir `yookassa`; sustituir el bloqueo duro por `environment` + `production_enabled` + allowlist de entorno |
| `controllers/WebhookController.php` | `POST /api/v1/webhooks/yookassa`: IP allowlist → persistir → verificar con `GET /v3/payments/{id}` → procesar → `200` |
| `src/Infrastructure/Payment/YooKassaWebhookProcessor.php` | Transacción: `bank_transactions` → `deposit_requests.confirmed` → remesa a `compliance_review` → asiento |
| `src/commands/PaymentsController.php` | `yii payments/sync-yookassa`: polling de `pending` + barrido `created_at_gte` para conciliación |
| `config/web.php` | Ruta del webhook (fuera de `api/v1` autenticado, pero con allowlist y rate limit) |
| Migración de cuentas contables | Sembrar `ledger-yookassa-funds-rub` (activo) y `ledger-yookassa-deposits-rub` (pasivo) |
| Migración de verificación | `bank_webhook_events.verification_method`, `verification_result`, `provider_created_at` |

**Seguridad de credenciales:** `bank_connections.account_token` documenta explícitamente «no guardar credenciales aquí». `shopId` puede ir en `configuration`; el `secretKey` debe ir en el gestor de secretos y guardarse solo como referencia.

**Dato de encaje clave:** `deposit_requests.provider_payment_id` ya tiene índice único, así que un webhook duplicado no puede crear dos depósitos; aun así el procesador debe ser idempotente a nivel de evento y de asiento (`deposit:{txId}:{direction}`).

---

## 5. Flujo operativo

### A. Fondeo con tarjeta/billetera (redirect)

1. Cliente crea remesa → `awaiting_payment`.
2. `POST /api/v1/remittances/{id}/deposit` con método YooKassa tarjeta.
3. Backend crea `deposit_requests` (`pending`, `payment_reference`, `expires_at`) y llama `POST /v3/payments` con `confirmation.type=redirect`.
4. Guarda `provider_payment_id` y devuelve `confirmation_url` al frontend.
5. Cliente paga (3-DS incluido).
6. Webhook `payment.succeeded` → IP allowlist → `GET /v3/payments/{id}` → validar importe/moneda/metadata.
7. Transacción: insertar `bank_transactions` (`provider_transaction_id=payment.id`, `source='api'`), marcar depósito `confirmed`, remesa → `compliance_review`, asiento doble (debit fondos / credit depósitos).
8. Sin webhook en N minutos → polling.

### B. Fondeo con СБП QR

1. Igual que A, pero `confirmation.type=qr` + `payment_method_data.type=sbp`.
2. Guardar `confirmation_data` en `qr_payload` y la caducidad en `qr_expires_at`.
3. El frontend dibuja el QR con ese payload.
4. El cliente escanea desde **cualquier** app bancaria rusa participante en СБП.
5. Mismo webhook y misma conciliación que A.

### C. Desembolso a beneficiario en RF (opcional)

1. Remesa `approved` → `payout/create` → `payout_orders` (`pending`).
2. `POST /v3/payouts` con `payout_destination` (tarjeta, YuMoney o СБП), `amount`, `metadata.payout_public_id`, `Idempotence-Key = payout.public_id`.
3. Guardar `provider_reference = payout.id` y el payload en `payout_attempts`.
4. Webhook `payout.succeeded` / `payout.canceled` → `paid` / `failed` → asiento de débito.
5. **No aplica a Cuba**: YooKassa no paga CUP ni a bancos cubanos.

### D. Conciliación y casos borde

| Caso | Tratamiento |
|---|---|
| Pago sin `deposit_request` que lo reclame | `reconciliation_cases` (`orphan_payment`) |
| Importe o moneda distintos | `reconciliation_cases` (`amount_mismatch`); no acreditar automático |
| Pago `succeeded` después de expirar la remesa | Reembolso (`POST /v3/refunds`) o crédito manual, nunca reactivar la remesa |
| Webhook duplicado/fuera de orden | Dedup en `bank_webhook_events` + máquina de estados |
| Reembolso | `POST /v3/refunds` + evento `refund.succeeded` + asiento inverso |
| Contracargo | Fuera de la API: gestión manual con el panel y `reconciliation_cases` |

---

## 6. Tarifas, límites y economía

| Concepto | Dato |
|---|---|
| Comisión base (tarjeta, YuMoney, SberPay, T-Pay, Alfa Pay) | **3,5%** |
| Promo con «Чеки от ЮKassa» | **2,8% + 1%** por recibo (≈3,8%) |
| СБП C2B | **Cotización individual** (en el mercado ruso suele ser muy inferior a tarjetas; verificar contrato) |
| IVA | **22% sobre la comisión** (desde 2026) |
| Cuota mensual | No |
| Liquidación | Siguiente día hábil a cuenta bancaria rusa |
| Límite pago con tarjeta | 350.000 ₽/operación y 700.000 ₽/mes |
| Límite СБП | 700.000 ₽ (ampliable a 1.000.000 ₽) |
| Límite payout tarjeta | 5–500.000 ₽; 20/día; 1.500.000 ₽/mes |
| Límite payout СБП | 1–500.000 ₽ |

**Impacto real en el margen** (remesa de 10.000 ₽):

| Riel | Comisión | Con IVA 22% | Coste por remesa |
|---|---|---|---|
| Tarjeta, sin recibos | 3,5% | 4,27% | ≈427 ₽ |
| Tarjeta + recibos | 3,8% | 4,64% | ≈464 ₽ |
| СБП (referencia 0,7%) | 0,7% | 0,85% | ≈85 ₽ |

Para un negocio de remesas con márgenes de 2–5%, **cobrar con tarjeta al 4,3–4,6% puede consumir todo el margen**. СБП no es un extra: es la diferencia entre un corredor viable y uno que pierde dinero. Esto refuerza que el QR СБП debe ser el método por defecto, no la tarjeta.

---

## 7. Requisitos de conexión y compliance

1. **Entidad rusa** (ООО o ИП) con cuenta bancaria en Rusia. No residentes pueden conectarse con documentos apostillados, pero necesitan igualmente estructura y cuenta rusas.
2. **Documentos:** INN, datos de la organización, pasaporte del director y beneficiarios, verificación del sitio, firma del contrato.
3. **Verificación del sitio y de la actividad.** YooKassa revisa qué se vende y a quién. Un sitio de remesas RUB → CUP es actividad de alto riesgo y puede ser rechazado o requerir la licencia de operador de transferencias (registro del Banco de Rusia).
4. **115-ФЗ / AML:** identificación de clientes, justificación de pagos, congelamientos y solicitudes de documentos. El corredor RU → Cuba es sensible.
5. **54-ФЗ:** recibos fiscales. YooKassa puede emitirlos; la tarifa promo depende de usar su servicio de cheques. Confirmar con contabilidad si la comisión de remesa está exenta de IVA (servicios financieros) o no.
6. **Sanciones:** Cuba está sancionada por EE. UU. y la UE. Aunque YooKassa opere bajo jurisdicción rusa, la exposición de bancos corresponsales y la nuestra como plataforma debe evaluarse con asesoría legal.
7. **YooKassa no es banco de liquidación** ni otorga licencia de remesas: es un proveedor de cobro.

---

## 8. Aciertos y desaciertos para SEDERG_PAY

### Aciertos

| # | Acierto | Por qué importa |
|---|---|---|
| 1 | Integración REST simple con **Basic auth** | Sin mTLS, sin ЭП, sin ГОСТ, sin certificados de УЦ ruso: se prototipa en días |
| 2 | **Sandbox inmediato** (alta de tienda de prueba) | Se puede construir el adaptador antes de tener contrato |
| 3 | **СБП integrado** con QR dinámico | Es el riel más barato y el más usado por el pagador ruso |
| 4 | **Idempotencia nativa** (`Idempotence-Key`) | Coincide con nuestro patrón de `idempotency_keys` |
| 5 | Webhooks + consulta por API + listado de pagos | Permite webhook, polling y conciliación con el mismo proveedor |
| 6 | **Liquidación T+1** a cuenta rusa | Flujo de tesorería predecible |
| 7 | Documentación excelente, con ejemplos y OpenAPI | Menos tiempo de desarrollo y menos ambigüedad |
| 8 | Multi-método (tarjeta, СБП, YuMoney, SberPay, T-Pay, Alfa Pay) | Un solo contrato cubre varios rieles |
| 9 | **Выплаты** a personas físicas en RF | Cubre la pata de entrega si algún día hay beneficiarios en Rusia |
| 10 | Encaje directo con `DynamicQrProvider` | El QR de СБП no exige cambios de interfaz |

### Desaciertos

| # | Desacierto | Impacto / mitigación |
|---|---|---|
| 1 | **No resuelve la pata Cuba/CUP** | Solo cubre el 50% del corredor. Necesitamos otro proveedor para el desembolso |
| 2 | **Payouts solo a personas físicas y destinos rusos** | Inútil para Cuba; para RF limita el modelo |
| 3 | **Coste de tarjeta 4,3–4,6% con IVA** | Puede anular el margen. Usar СБП por defecto |
| 4 | **Límites bajos** (tarjeta 350.000 ₽/op; payout 1,5 M ₽/mes) | Frena remesas grandes y volumen alto |
| 5 | **Webhooks sin firma criptográfica** | Dependemos de IP allowlist + re-consulta; más código y más superficie de error |
| 6 | **Sandbox sin СБП ni payouts reales** | El riel principal y el desembolso no se prueban end-to-end antes de producción |
| 7 | **Requiere ООО/ИП rusa y cuenta rusa** | Mismo bloqueador que Sber/T-Bank |
| 8 | **Alto riesgo de rechazo por actividad de remesas** | Sin licencia de operador de transferencias, el alta puede caerse |
| 9 | **115-ФЗ y congelamientos** | Cuentas bloqueadas, solicitudes de documentos, fricción operativa |
| 10 | **Reembolsos y contracargos** | Coste y riesgo de fraude en tarjeta; el QR СБП reduce este riesgo |
| 11 | **Dependencia de un solo PSP** | Sin plan B, una caída o un cierre de cuenta detiene el negocio |
| 12 | **No es banco ni licencia de remesas** | No sustituye la habilitación regulatoria del corredor |

---

## 9. Plan de implementación por fases

### Fase 0 — Adaptador y webhook (sin contrato)
- [x] `YooKassaClient` + `YooKassaSbpQrProvider` + `YooKassaHostedProvider` con pruebas contra fixtures JSON (sin red).
- [x] `WebhookController` con IP allowlist, dedup y re-consulta.
- [x] `yii payments/sync-yookassa` (polling + barrido).
- [x] Migración de cuentas contables y de columnas de verificación.
- [x] Script de integración para los casos de conciliación (duplicados, importe erróneo, pago tardío, reembolso) con base de datos: `tests/integration/yookassa_webhook_smoke.php`. Pendiente de ejecutar en el entorno Docker (el equipo local no tiene `pdo_pgsql`).

### Fase 1 — Sandbox con tienda de prueba
- [ ] Alta en `https://yookassa.ru/joinups?createTestShop=true`.
- [ ] Probar tarjeta `5555 5555 5555 4444` y YuMoney.
- [ ] End-to-end: pago → webhook → `bank_transactions` → depósito `confirmed` → `compliance_review` → asiento.
- [ ] Verificar reembolso.

### Fase 2 — Producción controlada
- [ ] Contrato y credenciales reales en gestor de secretos.
- [ ] Activar `YOOKASSA_ENVIRONMENT=production`, la conexión de producción y los métodos (la migración los siembra inactivos).
- [ ] Una transacción real pequeña con tarjeta y otra con СБП.
- [ ] Monitoreo, alertas y conciliación diaria contra el panel.

### Fase 3 — Escala
- [ ] СБП como método por defecto.
- [ ] Segundo PSP (T-Bank/Sber) como failover.
- [ ] Выплаты en RF si hay beneficiarios allí.
- [ ] Resolver la pata Cuba con proveedor independiente.

---

## 10. Decisión recomendada

**YooKassa es la mejor opción como riel de cobro RUB por su simplicidad, su sandbox y su СБП. No es una solución completa para SEDERG_PAY.**

- **Sí:** integrarla como cobro principal en RUB, con СБП QR por defecto y tarjeta como respaldo.
- **No:** asumir que resuelve el corredor completo. La entrega en CUP necesita otro proveedor.
- **Riesgo principal:** el alta (actividad de remesas + licencia) y el coste de tarjeta.
- **Regla de diseño:** no activar producción hasta que existan webhook autenticado, polling de respaldo, conciliación y asiento probados. La fase 0 ya implementa esos mecanismos (ver sección 12), pero aún faltan pruebas de integración y una transacción real de prueba.

---

## 11. Referencias

- Documentación: https://yookassa.ru/developers
- Pagos: https://yookassa.ru/developers/payment-acceptance
- СБП: https://yookassa.ru/developers/payment-acceptance/methods/sbp
- Webhooks: https://yookassa.ru/developers/using-api/webhooks
- Выплаты: https://yookassa.ru/developers/payouts
- Sandbox: https://yookassa.ru/joinups?createTestShop=true
- Tarifas: https://yookassa.ru/fees
- Registro de operadores de transferencias (Banco de Rusia): https://www.cbr.ru/psystems/reestropers/

---

## 12. Estado implementado (rama `feature/yookassa-integration`)

### 12.1 Qué quedó en código

| Capa | Archivos | Función |
|---|---|---|
| Cliente/API | `src/Infrastructure/Payment/YooKassa/{YooKassaConfig,YooKassaClient,YooKassaGateway,YooKassaMoney,YooKassaApiException,YooKassaTransientException,YooKassaIpAllowlist}.php` | HTTP Basic, idempotencia, reintentos 429/5xx, allowlist de IP y configuración por entorno. |
| Providers | `YooKassaSbpQrProvider.php`, `YooKassaHostedProvider.php`, `HostedPaymentProvider.php` | QR dinámico СБП y pago por redirección; `FundingPaymentProviderFactory` los resuelve solo si `YOOKASSA_ENVIRONMENT` coincide con el entorno pedido. |
| Persistencia | `YooKassaDepositRepository.php` | `bank_webhook_events` como bandeja idempotente, `bank_transactions`, confirmación del depósito asiento `ledger-yookassa-*`, casos de conciliación. |
| Webhook | `controllers/WebhookController.php` + ruta `POST api/v1/webhooks/yookassa` | IP allowlist (excepto bypass local explícito), rate limit, re-consulta `GET /v3/payments|refunds`, dedup por hash events, 200/503. |
| Polling | `src/commands/PaymentsController.php` + `deploy/sederg-payments.cron` | `yii payments/sync-yookassa --limit=50` cada 5 min sobre depósitos pendientes de 48 h. Usa el mismo procesador idempotente. |
| Datos | `migrations/m261123_000020_create_yookassa_integration.php` | Columnas de verificación, conexiones sandbox/producción, cuenta de comercio lógica, métodos y cuentas contables. |
| Frontend | `frontend/src/{api.ts,App.tsx}` | Tipos de `confirmation_url`, redirección automática al pago alojado, panel “Ir a pagar”, textos de métodos YooKassa. |
| Pruebas | `tests/Unit/YooKassa*Test.php`, `tests/Unit/Support/FakeYooKassaGateway.php` | Cliente (auth, idempotencia, reintentos, errores), providers, allowlist y factory. `php vendor/bin/phpunit`: 80 tests / 151 aserciones en verde. |
| Pruebas de integración | `tests/integration/yookassa_webhook_smoke.php` | Casos de conciliación contra PostgreSQL: confirmación, duplicado, importe erróneo, pago tardío y reembolso. Se ejecuta dentro de una transacción que se revierte. Conectado al job `postgres-integration` de `.github/workflows/ci.yml`. |

### 12.2 Flujo de un pago

1. `POST api/v1/remittances/{publicId}/deposit` con `ru_yookassa_sbp` o `ru_yookassa_card`.
2. Se resuelve la conexión `yookassa` del entorno del método; se crea el pago en la API con `Idempotence-Key = payment_reference` y `metadata.payment_reference`.
3. СБП devuelve `confirmation_data` (QR); tarjeta devuelve `confirmation_url` (redirect). Se guarda `provider_payment_id` y el servidor construye el `return_url` con `?yookassa_return=1&deposit=<deposit_public_id>` (nunca se acepta un `return_url` del cliente).
4. El webhook (o el cron) re-consulta el pago; solo con `status=succeeded`, `paid=true`, importe/moneda/metadatos coincidentes se confirma el depósito, se transiciona a `compliance_review` y se asienta el cargo.
5. Al volver el navegador al SPA, `GET api/v1/payments/yookassa/return/{depositPublicId}` re-consulta la API por `provider_payment_id` y usa el mismo processor idempotente. La UI limpia la URL, muestra solo un aviso (`Pago realizado correctamente`) y nunca expone el JSON de la pasarela.
6. Los casos huérfanos, desfasados o con importe distinto se registran en `reconciliation_cases` sin mover dinero. Los reembolsos revierten el asiento y marcan el depósito como `refunded`.

### 12.3 Puesta en marcha (sandbox)

1. Copiar variables de `.env.example` al entorno: `YOOKASSA_SHOP_ID`, `YOOKASSA_SECRET_KEY`, `YOOKASSA_ENVIRONMENT=sandbox`, `YOOKASSA_RETURN_URL`.
2. Ejecutar la migración. Las credenciales **no** se guardan en BD; `bank_connections.account_token` solo es una referencia.
3. Configurar en YooKassa la URL `https://<host>/api/v1/webhooks/yookassa` y los eventos `payment.succeeded`, `payment.canceled`, `refund.succeeded`.
4. En la tienda de prueba, activar manualmente `ru_yookassa_card` (tarjeta `5555 5555 5555 4444`) o `ru_yookassa_sbp` si el sandbox ya soporta СБП. Los métodos se siembran con `is_active=false` y `production_enabled=false`.
5. Instalar el cron de conciliación y verificar `yii payments/sync-yookassa`.
6. Ejecutar el smoke test de conciliación dentro del contenedor: `docker compose exec -T backend php tests/integration/yookassa_webhook_smoke.php`. No deja datos (todo se revierte). En CI se ejecuta automáticamente en el job `postgres-integration`.
7. Diagnóstico operativo (solo lectura): `docker compose -f docker-compose.yml -f docker-compose.production.yml exec -T backend php yii payments/check-yookassa --probe=1`. Verifica entorno, presencia de credenciales (sin exponerlas), conexión, cuentas receptoras, métodos activos, cuentas contables que necesita el webhook, depósitos pendientes y últimos eventos fallidos; con `--probe` valida las credenciales contra la API. Debe terminar con `Resultado: OK`.

### 12.4 Límites de esta fase

- **No se activa producción**: la conexión de producción y sus métodos quedan inactivos; hace falta contrato, verificación del sitio y prueba real.
- **Sin payouts**: los eventos `payout.*` se ignoran.
- **Autenticación del webhook**: YooKassa no firma; se mitiga con IP + re-consulta. El bypass `YOOKASSA_WEBHOOK_IP_CHECK=disabled` solo se acepta junto a `SEDERG_AUTH_MODE=development`.
- **Pruebas pendientes de ejecución**: el smoke test de integración ya está escrito, pero requiere PostgreSQL/`pdo_pgsql` (ejecutarlo dentro del contenedor del backend). Tampoco se probó dedup bajo concurrencia real, solo la reentrega secuencial del mismo evento.
- **Validación de YooKassa pendiente**: los rangos de IP y el formato exacto de `confirmation_data`/`confirmation_url` deben contrastarse con el panel/documentación vigente antes de producción.

### 12.5 Checklist para producción (lo que ya no depende del repositorio)

El código ya tiene las barreras; falta ejecutar estos pasos en el entorno real. **No se puede activar YooKassa desde el repositorio sin credenciales y acceso al servidor.**

1. **Contrato y alta**: firmar con YooKassa, verificar el sitio y obtener `shopId` + `secretKey` de producción. Sin esto no hay cobro real posible.
2. **Secretos en el servidor**: añadir al `.env` de UpCloud (secret `DEPLOY_ENV` del workflow):
   - `YOOKASSA_SHOP_ID`, `YOOKASSA_SECRET_KEY`
   - `YOOKASSA_ENVIRONMENT=production`
   - `YOOKASSA_RETURN_URL` → raíz HTTPS del SPA (`https://sedergsoft.github.io/SedergPay_oficial/`), nunca el dominio de la API: Caddy respondería JSON y el usuario vería la respuesta cruda. El backend añade automáticamente `?yookassa_return=1&deposit=<uuid>`; el SPA consume `GET /api/v1/payments/yookassa/return/{uuid}` y muestra solo el aviso de éxito.
   - `SEDERG_TRUSTED_PROXIES=172.16.0.0/12` (o el CIDR real de la red Docker donde corre Caddy); sin esto el webhook verá la IP del proxy y será rechazado.
   - `SEDERG_AUTH_MODE=production`, `YOOKASSA_WEBHOOK_IP_CHECK=enforce`.
   `docker-compose.yml` ya propaga todas estas variables al contenedor del backend. El script de deploy falla antes de desplegar si falta alguna con `YOOKASSA_ENVIRONMENT=production`, y `deploy/verify-upcloud.sh` ejecuta `php yii payments/check-yookassa --probe=1` después del despliegue, fallando si el diagnóstico reporta problemas.
   - `YOOKASSA_ALLOW_TEST_KEYS=1` **solo** si aún se valida con una tienda `test_`; sin este escape, producción rechaza la clave de prueba (y el deploy falla). Quitarlo al pasar a la clave real.
3. **Migración**: desplegar a `main` (el workflow de deploy aplica migraciones) o ejecutar `php yii migrate` manualmente. La migración siembra la conexión de producción y los métodos, todos inactivos.
4. **Activación controlada en el back-office** (requiere admin autenticado):
   - Listar conexiones con `GET /api/v1/admin/bank-connections` y activar la de producción con
     `PUT /api/v1/admin/bank-connections/{id}` y
     `{"status":"active","configuration":{"production_enabled":true}}`. El backend exige además que `YOOKASSA_ENVIRONMENT=production`.
   - Activar la cuenta receptora `yookassa` de producción (`PUT /api/v1/admin/funding-accounts/{publicId}` con `status=active`).
   - Activar **primero solo la tarjeta**: `PUT /api/v1/admin/funding-methods/ru_yookassa_card` con
     `{"is_active":true,"configuration":{"provider":"yookassa","payment_method":"bank_card","confirmation":"redirect","production_enabled":true}}`.
     El backend rechaza la activación si `production_enabled` no es `true`.
   - Activar `ru_yookassa_sbp` después de que YooKassa confirme la cotización individual de СБП.
5. **Webhook en el panel de YooKassa**: registrar `https://<API_DOMAIN>/api/v1/webhooks/yookassa` y los eventos `payment.succeeded`, `payment.canceled`, `refund.succeeded`.
6. **Cron de conciliación**: `deploy/deploy-upcloud.sh` lo instala automáticamente al desplegar (idempotente). Si se desplegó manualmente, ejecutar `crontab backend/deploy/sederg-payments.cron` en el servidor.
7. **Prueba real mínima**: una transacción pequeña con tarjeta, verificar webhook → `confirmed` → `compliance_review` → asiento, y luego un reembolso de prueba.
8. **Monitorización**: alertar si `bank_webhook_events.processing_status='failed'`, si hay `reconciliation_cases` abiertos o si el cron no corre.

**Barreras ya implementadas**: `YOOKASSA_ENVIRONMENT` debe coincidir con el entorno pedido, `production_enabled` debe ser `true`, la conexión debe estar activa, el webhook se re-consulta por API y los importes se validan antes de asentar. Si falta cualquiera, el pago se rechaza o queda en conciliación, nunca se acredita.

### 12.6 Estado desplegado con datos de prueba (2026-11-23)

Se ejecutaron los pasos 1-4 y 6 del checklist anterior en el servidor UpCloud usando el **`shopId` real de la tienda de prueba** y una **clave `test_`** (no mueve dinero real):

- `.env` del servidor respaldado en `~/sederg-pay/.env.bak-yookassa-20261123-104704` (y copias adicionales antes de cada rotación). El secreto **nunca se guarda en el repositorio**.
- Valores activos: `YOOKASSA_SHOP_ID=1540253`, `YOOKASSA_SECRET_KEY` = clave temporal `test_…` del usuario (rotación pendiente), `YOOKASSA_ENVIRONMENT=production`, `YOOKASSA_API_BASE=https://api.yookassa.ru/v3`, `YOOKASSA_RETURN_URL=https://sedergsoft.github.io/SedergPay_oficial/`, `YOOKASSA_WEBHOOK_IP_CHECK=enforce`, `YOOKASSA_ALLOW_TEST_KEYS=1` (necesario para aceptar la clave `test_` con entorno production), `SEDERG_TRUSTED_PROXIES=172.16.0.0/12`.
- Conexión de producción (id 3) activa con `production_enabled=true`; cuenta receptora de producción activa.
- `ru_yookassa_card` activo con `production_enabled=true`; `ru_yookassa_sbp` dejado **inactivo** a la espera de confirmación comercial.
- Cron de conciliación instalado y verificado (cada 5 min).
- Webhook registrado en el panel de YooKassa y **verificado con un evento real**: llegó `payment.succeeded` del pago `32963352-000f-5001-a000-1d4fab7cc7ae`, con `verification_method=ip_allowlist+api_refetch`, `verification_result=verified` y `processing_status=processed`. Una petición desde IP no autorizada devuelve **403**.
- Pago real contra la API (tienda de prueba): creado en `pending`, re-consultado correctamente y confirmado después como `succeeded` / `paid=true`, con `metadata.payment_reference` conservado. Al tener `capture=true`, no se puede cancelar (`400` de YooKassa); se cancelaría con un reembolso.
- Los datos generados por esa comprobación se eliminaron: `bank_webhook_events=0`, `bank_transactions=0`, `reconciliation_cases=0`.
- Smoke test ejecutado contra la BD de producción con `SEDERG_SMOKE_ENVIRONMENT=production`: pago, duplicado, importe erróneo, pago tardío, reembolso y asientos contables en verde. Todo se ejecutó en una transacción revertida, **sin dejar filas**.

**Pendiente (requiere tu cuenta de YooKassa):**

1. Reemplazar la clave `test_…` por la definitiva de producción en `.env` **y en el secret `DEPLOY_ENV` de GitHub** (si está configurado, un deploy posterior sobrescribe el `.env` del servidor). El `shopId=1540253` ya está instalado. Mientras siga la clave `test_`, mantener `YOOKASSA_ALLOW_TEST_KEYS=1`; al instalar la clave real, eliminar ambas.
2. Si el dominio definitivo del SPA cambia, actualizar `YOOKASSA_RETURN_URL` en `.env` y en el secret `DEPLOY_ENV` de GitHub. Confirmar además el CIDR real de `SEDERG_TRUSTED_PROXIES` (el actual `172.16.0.0/12` cubre la red interna de Docker).
3. Hacer una transacción pequeña real con la tienda de producción y verificar webhook → `confirmed` → `compliance_review` → asiento; después activar СБП.

Para repetir la comprobación sin dejar datos:

```bash
docker compose -f docker-compose.yml -f docker-compose.production.yml exec -T \
  -e SEDERG_SMOKE_ENVIRONMENT=production backend php tests/integration/yookassa_webhook_smoke.php
```

### 12.7 Retorno al SPA y aviso al usuario

`YOOKASSA_RETURN_URL` apunta a la raíz del SPA. Al crear cada pago, `FundingController` añade `yookassa_return=1&deposit=<deposit_public_id>`; YooKassa redirige al navegador a esa URL exacta (no se le pasa el objeto del pago).

El SPA elimina esos parámetros de la barra de direcciones y llama a:

```
GET /api/v1/payments/yookassa/return/{deposit_public_id}
```

Respuestas posibles (siempre JSON mínimo, nunca el payload de YooKassa):

| `status` | Significado | Aviso en la UI |
|---|---|---|
| `confirmed` | `succeeded` + `paid=true`; depósito confirmado por el processor idempotente | “Pago realizado correctamente. Tu remesa pasó a revisión.” |
| `pending` | pago aún no confirmado por la pasarela | “Estamos confirmando tu pago. Te avisaremos en unos segundos.” |
| `canceled` / `failed` | pago cancelado, no encontrado o inválido | “No pudimos confirmar el pago. Revisa el estado de tu remesa.” |

El endpoint exige el mismo usuario autenticado dueño de la remesa, aplica rate limit y **re-consulta `GET /v3/payments/{id}`** usando el `provider_payment_id` guardado. El navegador solo aporta un UUID; no puede marcar un pago como cobrado. El evento se registra en `bank_webhook_events` con `verification_method=api_refetch+browser_return`, distinto del `ip_allowlist+api_refetch` del webhook.
