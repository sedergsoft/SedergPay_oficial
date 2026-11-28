# EnZona — hoja de ruta y lista de tareas de integración

Estado: **PLANIFICACIÓN. SIN CAMBIOS DE CÓDIGO.** Este documento se entrega antes de implementar. No habilita cobros ni desembolsos reales.

Fecha de investigación: 2026-11-25. Fuentes: PaymentAPI v1.0.0 reconstruida de SDKs comunitarios, documentación de SDK Java/Dart/PHP/Python y exploración del repositorio `SEDERG_PAY`. La documentación oficial de EnZona está detrás de cuenta de comercio y no fue accesible desde este entorno.

---

## 1. Resumen ejecutivo y recomendación

**Objetivo del usuario:** integrar EnZona para cubrir el lado cubano de las transferencias (fondeo en CUP y, si el contrato lo permite, entrega en Cuba).

**Conclusión técnica:** EnZona ya existe en el proyecto como un método sembrado en BD, inactivo y en sandbox; **no hay integración real**. El contrato público reconstruido cubre **cobro de comprador a comercio** (`PaymentAPI v1.0.0`) y QR de pago a comercio/persona (`QR API v1.0.0`). **No hay contrato público verificable de transferencia o payout de comercio hacia usuario** (`XMET_AccountAPI`, `XMET_AccountingOperationAPI`, `ClaimAPI` aparecen citados en SDKs comunitarios, pero sin especificación utilizable).

**Recomendación:**

1. **MVP alcanzable:** usar `PaymentAPI` como **fondeo CUP entrante**: el remitente cubano paga a la cuenta comercial SEDERG_PAY en EnZona. Esto encaja con el contrato confirmado y con la arquitectura existente (factory de proveedores, `deposit_requests`, webhook idempotente, ledger, conciliación).
2. **La entrega en Cuba NO se resuelve con `PaymentAPI` por sí sola.** El desembolso al beneficiario sigue siendo simulado (`provider='simulator'`) y debe permanecer así hasta que EnZona confirme formalmente un producto de payout o se contrate un operador alterno (efectivo/transferencia bancaria).
3. **No activar producción** sin: credenciales sandbox/producción, Swagger oficial exportado, validación del flujo real, firma de callbacks (si existe), alcance de reembolsos y respuesta escrita de EnZona sobre payouts.
4. Trabajar EnZona como **proveedor paralelo a YooKassa**, reutilizando sus patrones; no especializar más el código con `str_starts_with('ru_yookassa_')`.

**Principio rector:** ningún crédito al ledger sin estado final consultado por el servidor y validación de referencia, importe, moneda y cuenta. Ningún `complete` reintentado a ciegas.

---

## 2. Alcance y no alcance

### Alcance de esta hoja de ruta

- Fondeo entrante en Cuba con EnZona (CUP) para remesas `CU → RU` y cualquier flujo donde el pagador esté en Cuba.
- Adaptador OAuth2 + cliente HTTP + QR/link de confirmación + consulta de estado + webhook/notify + reconciliación + reembolsos/cancelaciones.
- Modelo de datos, estados, idempotencia, secretos, pruebas y despliegue por fases.
- Puente para decidir el desembolso en Cuba (payout) con un gate explícito.

### Fuera de alcance hasta nuevo aviso

- Payout real a beneficiario en Cuba (`PayoutController` seguirá con `simulator`).
- liquidez, convertibilidad RUB/CUP, operadores de efectivo, SLA de entrega: requieren decisión de negocio y contrato separado.
- Uso de QR de persona a persona como sustituto de un canal comercial contratado (riesgo regulatorio y de conciliación).
- Cambios de branding/documentos pendientes que ya existen en el árbol de trabajo; no se tocarán.

---

## 3. Hallazgos de investigación

### 3.1 API de EnZona (contrato reconstruido; verificar con Swagger oficial)

| Ítem | Estado | Detalle |
|---|---|---|
| Entorno producción | verificado por múltiples fuentes | `https://api.enzona.net` |
| Entorno sandbox | verificado por múltiples fuentes | `https://apisandbox.enzona.net` |
| Token | verificado | `POST {base}/token`, `Authorization: Basic base64(consumer_key:consumer_secret)`, form `grant_type=client_credentials&scope=…`; respuesta `access_token`, `token_type`, `expires_in`, `scope`; **sin refresh token**, se reautentica |
| Scope de pago | verificado | `enzona_business_payment` |
| Scope QR | verificado por 2 fuentes | `enzona_business_qr` |
| Separador de scopes | **por confirmar** | OAuth2 usa espacio; un plugin WordPress usa coma |
| Crear pago | verificado | `POST /payment/v1.0.0/payments` |
| Listar pagos | verificado | `GET /payment/v1.0.0/payments` |
| Consultar pago | verificado | `GET /payment/v1.0.0/payments/{transaction_uuid}` |
| Completar/capturar | verificado | `POST /payment/v1.0.0/payments/{transaction_uuid}/complete` — **cobra al comprador** |
| Cancelar | verificado | `POST /payment/v1.0.0/payments/{transaction_uuid}/cancel` |
| Reembolsar | verificado | `POST /payment/v1.0.0/payments/{transaction_uuid}/refund` |
| Listar reembolsos | verificado | `GET /payment/v1.0.0/payments/refunds` |
| `confirm` | **reportado, no verificado** | `POST /payment/v1.0.0/payments/{transaction_uuid}/confirm` aparece en SDK PHP; también existe link `rel=confirm`, `method=REDIRECT` en `links[]` |
| `vendor/code`, `checkout/{uuid}` | **reportados, no verificados** | SDK PHP generado; confirmar vigencia |
| QR comercio | documentado en SDK | `POST /qr/v1.0.0/qr/merchant`, payload `amount`, `currency`, `description`, `return_url`, `notify_url` |
| QR persona | documentado en SDK | `POST /qr/v1.0.0/qr/account`, payload `amount`, `currency`, `description` — **no usar como pago comercial** |
| Webhooks firmados | **no conocidos** | No se encontró esquema de firma público; tratar cualquier callback como pista no confiable y reconsultar `get` |
| `return_url` | verificado | EnZona **no añade `transaction_uuid`** a la URL; hay que guardar la correlación propia |

Campos del payload de pago: `merchant_uuid`, `description`, `currency`, `amount.total` (string, 2 decimales), `amount.details.shipping|tax|discount|tip`, `items[]` (`name`, `description`, `quantity`, `price`, `tax`), `merchant_op_id` (**exactamente 12 dígitos**), `invoice_number`, `return_url`, `cancel_url`, `terminal_id`, `buyer_identity_code`.

Regla de totales: `total = Σ(price × quantity) + tax + shipping + tip − discount`. Errores `4083/4084` indican inconsistencia de totales/impuestos.

Estados reportados: `1111` Aceptada, `1112` Fallida, `1113` Pendiente, `1114` Reversada, `1115` Devuelta, `1116` Confirmada, `1117` Cancelada. La máquina de estados **no está publicada**; validar transiciones en sandbox.

**Limitación de confianza:** el SDK Java 2.0.0 declara explícitamente que el contrato fue reconstruido de SDKs comunitarios y probado offline; las versiones 1.x nunca funcionaron contra la API real. Todo lo anterior es insumo de diseño, no contrato definitivo.

### 3.2 Estado real del repositorio

- `backend/migrations/m261114_000019_add_enzona_funding_method.php` siembra `cu_enzona`: `CU`, `CUP`, `method_type='instant_qr'`, `provider_code='sedergpay_sandbox'`, `requires_reference=true`, `is_active=false`, `configuration.production_enabled=false`. Es una semilla, no una integración.
- `backend/src/Infrastructure/Payment/FundingPaymentProviderFactory.php` solo conoce `yookassa`, `sbp_c2b_sandbox`, `sbp_c2p_sandbox`, `sedergpay_sandbox`. Producción no-YooKassa lanza `DomainException`.
- `backend/controllers/FundingController.php::actionCreateDeposit()` genera, para Cuba, un URI no enrutable `sedergpay-sandbox://cuba-instant-qr?...` (rama `else` en líneas ~552-558). No es un QR bancario.
- `actionAdminUpdateMethod()`, `actionAdminCreateAccount()` y `actionAdminUpdateConnection()` tienen comprobaciones de producción específicas de YooKassa (`str_starts_with('ru_yookassa_')`, `bank_code='yookassa'`).
- `backend/controllers/PayoutController.php::actionCreate()` devuelve `provider='simulator'`; `actionSimulateComplete()` confirma manualmente y deja `reconciliation_pending`. No existe `PayoutProvider` ni adaptador real.
- Ya existen: interfaces `DynamicQrProvider`, `HostedPaymentProvider`, `PersonalQrProvider`; implementaciones YooKassa/SBP; `YooKassaWebhookProcessor`; `YooKassaConfig`, `YooKassaProductionGate`, `YooKassaDepositRepository`; comando `payments/sync-yookassa` + cron; tablas `bank_webhook_events` (con `verification_method`, `verification_result`, `provider_created_at`), `deposit_requests`, `payout_orders`, `payout_attempts`, ledger y `reconciliation_cases`.
- Pruebas: `FundingPaymentProviderFactoryTest::testCubaSandboxPayloadRemainsNonRoutable()` verifica el comportamiento actual; al reemplazar el fallback por EnZona real, esa prueba debe cambiar.
- Documentos base: `backend/docs/payment-provider-integration-readiness.md`, `backend/docs/yookassa-integration.md`, `docs/payment-methods-and-funding-accounts-plan.md`, `.github/workflows/ci.yml`.

**Conclusión del repo:** los puntos de extensión existen; hoy están especializados para YooKassa o hardcoded al simulador.

---

## 4. Decision Records (a aprobar antes de implementar)

| ID | Decisión | Recomendación | Estado |
|---|---|---|---|
| DR-01 | Producto EnZona a integrar en el MVP | `PaymentAPI` como fondeo CUP entrante (comprador → comercio SEDERG_PAY) | Propuesta, pendiente de aprobación |
| DR-02 | Modelo de cobro | Link de confirmación/hosted (`return_url`/`cancel_url`) primero; QR dinámico como segundo paso si `confirm`/QR están disponibles en sandbox | Propuesta |
| DR-03 | Entrega en Cuba (payout) | Mantener simulador hasta contrato de payout; **no** usar cobro EnZona como sustituto de entrega al beneficiario | Propuesta, bloqueada por respuesta de EnZona |
| DR-04 | Correlación | `merchant_op_id` de 12 dígitos + `invoice_number` derivados de `deposit.public_id`; guardar `transaction_uuid` en `deposit_requests` | Propuesta |
| DR-05 | Confirmación de pago | Callback/`notify_url` solo como pista; **siempre** reconsultar `GET payments/{uuid}` desde servidor antes de acreditar | Propuesta |
| DR-06 | `complete` | Solo el servidor, una sola vez, tras estado `1116`; si falla el transporte, hacer `get` y decidir, nunca reintentar a ciegas | Propuesta |
| DR-07 | Activación | `is_active=true` y `production_enabled=true` solo con gate propio `EnZonaProductionGate` y aceptación en staging | Propuesta |
| DR-08 | Secretos | Variables de entorno / secret manager; BD solo referencias `env:ENZONA_*`; nunca en Git | Obligatoria |
| DR-09 | Reembolsos | Operación back-office idempotente con revisión manual; reverso en ledger, nunca borrado de asientos | Propuesta |

---

## 5. Arquitectura objetivo

```mermaid
flowchart LR
    A[Remesa CU→RU] --> B[FundingController::actionCreateDeposit]
    B --> C[FundingPaymentProviderFactory: enzona]
    C --> D[EnZonaClient: token + create payment]
    D --> E[deposit_requests: transaction_uuid, merchant_op_id, snapshot]
    E --> F[Usuario paga en app EnZona / link confirm]
    F --> G[return_url / notify_url -> WebhookController::actionEnzona]
    G --> H[EnZonaWebhookProcessor: reconsultar GET]
    H --> I{estado final y referencia/importe válidos?}
    I -->|sí, 1116/1111| J[confirmar depósito -> compliance_review + ledger]
    I -->|no| K[reconciliation_cases / revisión manual]
    L[cron payments/sync-enzona] --> H
    J --> M[payout actual: simulador hasta DR-03]
```

**Separación obligatoria:** fondeo (entrada) ≠ liquidez ≠ desembolso (salida). El hecho de que EnZona confirme un cobro **no** autoriza a marcar la remesa como entregada.

---

## 6. Modelo de datos y estados

### 6.1 Persistencia nueva / ampliada

- Migración nueva (no editar la siembra original): actualizar `cu_enzona` a `provider_code='enzona'`, `configuration` con `environment`, `api_base_env`, `credential_refs`, `return_url_env`, `production_enabled=false`, `is_active=false` hasta Fase 3.
- `platform_funding_accounts` CU/CUP con `account_holder_name='SEDERG_PAY'`, `account_type='merchant_wallet'`, `account_identifier_ciphertext='env:ENZONA_MERCHANT_UUID'` y su `funding_account_methods`.
- `bank_connections` con `bank_code='enzona'`, filas `sandbox` y `production`, producción inactiva.
- Cuentas de ledger: `ledger-enzona-funds-cup`, `ledger-enzona-deposits-cup` (análogas a las de YooKassa).
- Columnas nuevas en `deposit_requests`: `provider_payment_id` (ya existe; usarlo para `transaction_uuid`), `provider_merchant_op_id`, `provider_status_code`, `provider_status_at`, `provider_environment`. Índices únicos por `(provider, provider_payment_id)` y `(provider, provider_merchant_op_id)`.
- `bank_webhook_events`: reutilizar `verification_method`, `verification_result`, `provider_created_at`; guardar hash del payload, `event_type`, `transaction_uuid`, `nonce/timestamp` si aplica.
- `payout_orders` / `payout_attempts`: no tocar hasta DR-03; cuando se resuelva, `provider='enzona'` con `provider_reference` real y request/response redactados.

### 6.2 Máquina de estados propuesta (lado fondeo)

| Interno | Condición | Proveedor |
|---|---|---|
| `awaiting_payment` | orden creada | `1113` Pendiente |
| `awaiting_payment` | usuario confirmó en app, aún no capturado | `1116` Confirmada |
| `funds_confirmed` / `compliance_review` | `complete` exitoso y reconsultado | `1111` Aceptada |
| `failed` | rechazo | `1112` Fallida |
| `reversed` | reverso | `1114` Reversada |
| `refunded` | reembolso | `1115` Devuelta |
| `cancelled` | cancelación/expiración | `1117` Cancelada |

Transiciones inválidas, pagos tardíos tras expiración, importes distintos y duplicados → `reconciliation_cases`, nunca crédito automático.

### 6.3 Idempotencia

- Clave interna `Idempotency-Key` ya implementada en `FundingController` y `PayoutController`: conservarla.
- `merchant_op_id`: 12 dígitos, único, derivado de un contador/UUID de la orden; persistirlo antes de llamar a EnZona.
- Un `transaction_uuid` por remesa; una sola orden por remesa (regla ya vigente en `actionCreateDeposit()`).
- Bloqueo de fila al procesar eventos; `bank_webhook_events` con hash idempotente.
- `complete`: verificar estado `1116`, marcar intención en BD, llamar, reconsultar; ante timeout, `get` decide. Ante `1111`, no volver a capturar.

---

## 7. Hoja de ruta por fases

| Fase | Objetivo | Entrada | Salida / aceptación | Bloqueada por |
|---|---|---|---|---|
| **0. Desbloqueo y decisiones** | Obtener acceso y respuestas oficiales | Cuenta de comercio | DR-01..DR-09 aprobados; credenciales sandbox; Swagger exportado; respuesta sobre payout | Registro EnZona y credenciales |
| **1. Spike sandbox** | Validar contrato real | Fase 0 | Script de prueba con token/create/get/confirm/complete/cancel/refund; fixtures y mapa de errores | Fase 0 |
| **2. Cimientos técnicos** | Cliente, config, gates, DB, secretos | Contrato validado | Adaptadores y migraciones listos; tests unitarios; producción sigue cerrada | Fase 1 para valores reales (se puede avanzar offline) |
| **3. Fondeo CUP (MVP)** | Remitente en Cuba paga con EnZona | Fase 2 | Flujo completo en staging: QR/link → pago → confirmación → ledger → estado de remesa | Fase 2 |
| **4. Desembolso en Cuba** | Definir entrega real | Respuesta EnZona sobre payout | Adaptador de payout **o** decisión documentada de operador alterno; simulador retirado solo si hay proveedor real | Fase 0 + DR-03 |
| **5. Conciliación y dinero invertido** | Operación sostenible | Fase 3 | Sync automático, reembolsos, reversos, reportes y runbook | Fase 3 |
| **6. Producción controlada** | Activar con guardarraíles | Fases 3-5 aprobadas | `production_enabled=true` solo tras validación; canary, monitoreo y rollback | Aprobación explícita |

**Secuencia sugerida:** Fase 0 y Fase 2 pueden solaparse parcialmente (el cliente se programas contra fixtures mientras llegan credenciales). Fase 3 no comienza hasta que el spike Fase 1 confirme el flujo. Fase 4 no comienza sin respuesta oficial.

---

## 8. Lista de tareas detallada

Convención: `[id] tarea — archivos — criterio de aceptación`. Tamaño: S/M/L.

### Fase 0 — Desbloqueo y decisiones (Producto / Integraciones)

- [E0-01] Registrar comercio SEDERG_PAY en `https://bulevar.enzona.net/` y habilitar sandbox. **Salida:** cuenta de comercio aprobada. (Bloqueante)
- [E0-02] Solicitar `consumer_key`, `consumer_secret`, `merchant_uuid`, `terminal_id`, scopes autorizados y URLs permitidas. **Salida:** secretos en gestor, nunca en chat/Git. (Bloqueante)
- [E0-03] Exportar Swagger/OpenAPI oficial desde `https://apisandbox.enzona.net/store/` (API Store con cuenta de comercio) y guardarlo como `backend/docs/spec/enzona-payment-v1.0.0.yaml` (sin secretos). **Salida:** especificación canónica que reemplaza a los SDKs comunitarios. (Bloqueante)
- [E0-04] Preguntar formalmente por API de transferencia/payout commerce→usuario y por `XMET_AccountAPI` / `XMET_AccountingOperationAPI` / `ClaimAPI`. Ver §11. **Salida:** respuesta escrita; sin respuesta, DR-03 se mantiene cerrado. (Bloqueante)
- [E0-05] Confirmar si existen webhooks/firma, `notify_url`, reintentos, ventanas de validez y política de idempotencia. **Salida:** anexo de seguridad.
- [E0-06] Confirmar comisiones, plazos de liquidación, límites, monedas soportadas (CUP) y reembolsos parciales. **Salida:** matriz comercial para cotizaciones.
- [E0-07] Aprobar DR-01..DR-09. **Salida:** decisiones registradas en este documento con fecha y responsable.

### Fase 1 — Spike sandbox (Backend / Integraciones)

- [E1-01] Script manual de token: Basic + form, renovación sin refresh, manejo de `expires_in`. **Salida:** fixture de token; se confirma que el scope devuelto es el esperado.
- [E1-02] Crear pago de prueba con `merchant_op_id` de 12 dígitos, `items` y totales consistentes. **Salida:** `transaction_uuid`, `links[]` y validación de errores `4083/4084`.
- [E1-03]Seguir `rel=confirm` (REDIRECT) y verificar `get` antes/después de `complete`. **Salida:** mapa de estados observados `1113 → 1116 → 1111`.
- [E1-04] Probar `complete` dos veces y after timeout: confirmar comportamiento idempotente o de error. **Salida:** regla definitiva para DR-06.
- [E1-05] Probar `cancel` en `1113`/`1116` y `refund` en `1111`, incluyendo reembolso parcial si aplica. **Salida:** estados finales y errores.
- [E1-06] Probar QR de comercio (`/qr/merchant`) y endpoint `confirm`/`vendor/code`/`checkout` reportados. **Salida:** decidir DR-02 con evidencia.
- [E1-07] Verificar si `return_url`/`notify_url` reciben el `transaction_uuid` y si hay firma. **Salida:** diseño definitivo de `WebhookController::actionEnzona()`.
- [E1-08] Guardar peticiones/respuestas redactadas como fixtures en `backend/tests/Fixtures/EnZona/`. **Salida:** base para tests offline.
- [E1-09] Documentar hallazgos en `backend/docs/enzona-integration.md`Sección "Contrato validado". **Salida:** contrato de referencia interno.

### Fase 2 — Cimientos técnicos (Backend / DevOps)

- [E2-01] Crear `backend/src/Infrastructure/Payment/EnZona/EnZonaConfig.php` con `fromEnv()`: `ENZONA_CLIENT_ID`, `ENZONA_CLIENT_SECRET`, `ENZONA_API_BASE`, `ENZONA_ENVIRONMENT`, `ENZONA_RETURN_URL`, `ENZONA_CANCEL_URL`, `ENZONA_WEBHOOK_SECRET`, `ENZONA_WEBHOOK_IP_CHECK`. **Aceptación:** igualdad entorno solicitado vs configurado falla cerrada.
- [E2-02] Crear `EnZonaClient.php`: OAuth2 token con cache en memoria, timeouts, reintentos solo en errores transitorios, sin refresh token, Bearer, logging redactado. **Aceptación:** tests unitarios con mocks HTTP; secretos nunca en logs.
- [E2-03] Crear `EnZonaGateway.php`: `createPayment()`, `getPayment()`, `complete()`, `cancel()`, `refund()`, `listRefunds()`, normalización de estados `1111..1117` y excepciones `EnZonaApiException` / `EnZonaTransientException`. **Aceptación:** totales validados con decimales string; `merchant_op_id` de 12 dígitos generado por el dominio.
- [E2-04] Crear adaptadores `EnZonaHostedProvider.php` (`HostedPaymentProvider`) y, si aplica, `EnZonaQrProvider.php` (`DynamicQrProvider`) devolviendo `confirmation_url`/`payload`, `provider_payment_id`, `expires_at`, `environment`. **Aceptación:** interface existente sin cambios.
- [E2-05] Crear `EnZonaProductionGate.php` análogo a `YooKassaProductionGate::assertMethodAllowed()` con `flag()` y validación de `configuration.production_enabled`. **Aceptación:** gate falla cerrado.
- [E2-06] Ampliar `FundingPaymentProviderFactory.php`: rama `providerCode === 'enzona'` en `create()`/`createHosted()`, enviando config por entorno, sin romper YooKassa/SBP. **Aceptación:** tests de fábrica actualizados (incluida la prueba de payload no enrutable).
- [E2-07] Migración DB: activar catálogo EnZona controlado, cuentas, `bank_connections`, ledger, columnas e índices de §6.1. `safeDown()` reversible. **Aceptación:** migración aplicada en local y staging; sin secretos en BD (solo `env:ENZONA_*`).
- [E2-08] Registrar variables en `.env.example`, `docker-compose.yml`, `docker-compose.production.yml` y secret manager del deploy. **Aceptación:** arranque sin variables falla con mensaje claro, no con fatal.
- [E2-09] Generalizar comprobaciones de producción en `FundingController::actionAdminUpdateMethod()`, `actionAdminCreateAccount()` y `actionAdminUpdateConnection()` mediante un resolvedor de entorno por proveedor (`yookassa`, `enzona`). **Aceptación:** no quedarán `str_starts_with('ru_yookassa_')` ni `bank_code='yookassa'` como única barrera.
- [E2-10] Tests unitarios: `EnZonaConfigTest`, `EnZonaClientTest`, `EnZonaGatewayTest`, `EnZonaProductionGateTest`, actualización de `FundingPaymentProviderFactoryTest`. **Aceptación:** `php yii test` / PHPUnit verde; CI sin regresiones.
- [E2-11] Documentar `backend/docs/enzona-integration.md` con contrato, variables, estados, errores y operación. **Aceptación:** revisión de seguridad y operaciones.

### Fase 3 — Fondeo CUP entrante (MVP)

- [E3-01] En `FundingController::actionCreateDeposit()`: resolver entorno EnZona desde cuenta/método; buscar `bank_connections.bank_code='enzona'`; sustituir el fallback `sedergpay-sandbox://cuba-instant-qr` por la rama real. **Aceptación:** en sandbox se crea un pago EnZona real; en producción falla cerrado hasta Fase 6.
- [E3-02] Generar `return_url`/`cancel_url` **en servidor**, con referencia propia (`deposit=<uuid>`), nunca aceptar URL del cliente. **Aceptación:** sin open redirect; la correlación sobrevive aunque EnZona no devuelva `transaction_uuid`.
- [E3-03] Persistir `transaction_uuid`, `merchant_op_id`, estado y snapshot ampliado (`qr_type='enzona_wallet_qr'`, `environment`, `confirmation_url`). **Aceptación:** una sola orden por remesa; unicidad en BD.
- [E3-04] Añadir ruta `POST api/v1/webhooks/enzona => webhook/enzona` en `backend/config/web.php` y `actionEnzona()` en `WebhookController.php` con rate limit, verificación de firma/timestamp/nonce si el contrato la define, y reconsulta obligatoria vía `get`. **Aceptación:** callback no autenticado nunca acredita; errores 503 reintentables.
- [E3-05] Crear `EnZonaWebhookProcessor.php` (patrón `YooKassaWebhookProcessor`) y `EnZonaDepositRepository.php` si hace falta: registrar evento, validar importe/moneda CUP/referencia/cuenta/estado, confirmar depósito, transicionar a `compliance_review`, publicar ledger y abrir caso de reconciliación ante discrepancia. **Aceptación:** doble evento no duplica crédito; pago tardío tras expiración va a revisión.
- [E3-06] Exponer en respuesta de depósito `confirmation_url`/`qr_payload`, `provider_payment_id`, `expires_at`, `status`. **Aceptación:** `backend/docs/openapi.yaml` actualizado.
- [E3-07] Frontend: en `frontend/src/api.ts` y `frontend/src/App.tsx`, renderizar el QR/link de EnZona, estados pendiente/confirmado/rechazado/cancelado y sondeo controlado de estado del depósito. **Aceptación:** sin secretos en cliente; textos ES/RU en `frontend/src/i18n.ts`; sin regresión de tema (tokens existentes).
- [E3-08] Tests de integración `backend/tests/integration/enzona_webhook_smoke.php` basado en `yookassa_webhook_smoke.php`: pago confirmado, duplicado, importe distinto, pago tardío, cancelación y reembolso. **Aceptación:** todos los casos con asiento único y estado coherente.
- [E3-09] Habilitar `cu_enzona` en **sandbox** con cuenta de prueba y ejecutar remesa real de prueba `CU → RU` hasta `compliance_review`. **Aceptación:** extremo a extremo verificado y capturado en runbook.
- [E3-10] Revisión de seguridad: secretos, logs redactados, allowlist/IP si aplica, `SEDERG_TRUSTED_PROXIES`, anti-replay y límites. **Aceptación:** checklist firmado.

### Fase 4 — Desembolso en Cuba (gate de decisión)

- [E4-01] Si EnZona confirma API de payout: definir `PayoutProvider` + `EnZonaPayoutProvider`, persistir `provider_reference`, comprobante y `payout_attempts`, y sustituir `provider='simulator'` en `PayoutController::actionCreate()`. **Aceptación:** transición `payout_pending → paid` solo por confirmación consultada, nunca por `actionSimulateComplete()` en producción.
- [E4-02] Si **no** hay API de payout: documentar decisión de usar operador/efectivo o de limitar el producto a fondeo, y **no** activar EnZona como método de entrega. **Aceptación:** DR-03 actualizado y UI no ofrece EnZona como destino.
- [E4-03] Adaptar validación de métodos en `QuoteController::actionCreate()`, `RemittanceController::actionCreate()`, `BeneficiaryController::validatePayload()` y `frontend/src/api.ts` / `App.tsx` solo si hay payout real. **Aceptación:** cotizaciones no prometen entrega no contratada.
- [E4-04] Actualizar `backend/tests/Unit/RemittanceStateMachineTest.php` y pruebas de payout con el nuevo proveedor. **Aceptación:** imposible marcar `paid` sin evento verificable.

### Fase 5 — Conciliación, reembolsos y operación

- [E5-01] Añadir `actionSyncEnzona()` a `backend/src/commands/PaymentsController.php` (reconsulta de pendientes de últimas 48 h, reutiliza Processor) y registrarlo en `backend/deploy/sederg-payments.cron`. **Aceptación:** `php yii payments/sync-enzona --limit=50` verificado.
- [E5-02] Conciliación por estado/extracto: comparar `transaction_uuid`, `merchant_op_id`, importe, CUP, dirección y fecha; discrepancias a `reconciliation_cases`. **Aceptación:** reporte diario; ningún crédito automático sin match.
- [E5-03] Reversos y reembolsos back-office: comando/endpoint idempotente, aprobación dual, asiento compensatorio, auditoría. **Aceptación:** nunca se borra un asiento; el estado de la remesa es consistente.
- [E5-04] Runbook `docs/runbooks/enzona-operations.md`: caída del proveedor, timeout en `complete`, duplicados, pagos tardíos, rotación de credenciales, contacto de soporte. **Aceptación:** ejecutable por operaciones sin acceso a secretos.
- [E5-05] Actualizar `backend/docs/payment-provider-integration-readiness.md` y `backend/docs/openapi.yaml` con el nuevo estado. **Aceptación:** documentación coherente con el código.

### Fase 6 — Producción controlada

- [E6-01] Configurar credenciales de producción en secret manager y `bank_connections.bank_code='enzona'` con `environment='production'` y `status='inactive'`. **Aceptación:** secreto nunca en Git/BD en claro.
- [E6-02] Aprobación formal de los criterios de habilitación (§8 del documento de readiness) + prueba de una operación de bajo importe. **Aceptación:** acta de aprobación.
- [E6-03] Activar `configuration.production_enabled=true` y `is_active=true` solo para el método EnZona, con bandera de kill-switch. **Aceptación:** rollback documentado y probado.
- [E6-04] Monitoreo: errores de API, tiempo de confirmación, pagos pendientes >24 h, reembolsos, duplicados. **Aceptación:** alertas configuradas antes del primer cobro real.
- [E6-05] Despliegue por fases vía los workflows existentes (`backend/**` → `deploy.yml`, `frontend/**` → `deploy-pages.yml`). **Aceptación:** `main` verde, verificación en producción.

---

## 9. Variables de entorno (sin valores)

```
ENZONA_CLIENT_ID              # consumer_key
ENZONA_CLIENT_SECRET          # consumer_secret
ENZONA_API_BASE               # https://apisandbox.enzona.net | https://api.enzona.net
ENZONA_ENVIRONMENT            # sandbox | production
ENZONA_MERCHANT_UUID          # o referencia env:... en la BD cifrada
ENZONA_TERMINAL_ID
ENZONA_RETURN_URL             # URL del SPA controlada por servidor
ENZONA_CANCEL_URL
ENZONA_WEBHOOK_SECRET         # solo si el contrato define firma
ENZONA_WEBHOOK_IP_CHECK       # solo si aplica allowlist
```

Reglas: mismos secretos nunca en dos entornos; rotación con runbook `docs/runbooks/secret-rotation-and-restore.md`; la BD guarda `env:ENZONA_*`, nunca el valor.

---

## 10. Riesgos y mitigaciones

| Riesgo | Impacto | Mitigación |
|---|---|---|
| Contrato reconstruido, no oficial | Alto | Fase 0-01/03 bloqueante; fixtures y tests se revalidan contra Swagger oficial |
| No hay payout confirmado | Alto | DR-03; simulador permanece; no prometer entrega en UI |
| `complete` cobra al comprador y puede ser no idempotente | Alto | DR-06: estado `1116`, intención en BD, reconsulta tras timeout |
| Callback sin firma / `return_url` sin UUID | Alto | DR-05: callback solo pista; correlación propia; reconsulta obligatoria |
| Error de totales/impuestos (`4083/4084`) | Medio | Validación con decimales string en `EnZonaGateway`, tests de fixtures |
| Duplicidad de crédito | Alto | `Idempotency-Key`, `transaction_uuid` único, `bank_webhook_events`, bloqueo de fila |
| Pago tardío tras expiración de remesa | Medio | `reconciliation_cases`, no crédito automático; regla ya prevista en `RemittanceExpiryService` |
| Producción activada por error | Alto | `EnZonaProductionGate`, `production_enabled`, kill-switch y aprobación explícita |
| Secretos en logs/BD/Git | Alto | Redacción en `EnZonaClient`, referencias `env:*`, CI sin secretos |
| QR persona-a-persona usado como cobro comercial | Medio/Alto | DR-02: priorizar pago comercial; no usar `/qr/account` |
| Cambios ajenos en el árbol de trabajo | Bajo | No incluir branding/docx/uuid temporales en commits de EnZona |

---

## 11. Preguntas para EnZona (enviar textualmente)

1. ¿Existe una API documentada para transferencias o payouts desde la cuenta de comercio hacia la cuenta/billetera de un usuario final? ¿Cuál es su nombre, versión y Swagger?
2. ¿Están disponibles `XMET_AccountAPI`, `XMET_AccountingOperationAPI` y `ClaimAPI` para comercios? ¿Qué scopes requieren y qué operaciones permiten?
3. ¿El producto contratado permite cobrar en CUP a nombre de SEDERG_PAY desde Cuba? ¿Requiere entidad local o representante?
4. ¿Los webhooks/callbacks llevan firma, timestamp y nonce? ¿Cuál es el algoritmo, la ventana de validez y la política de reintentos? ¿Existe `notify_url` en `PaymentAPI` además de en `QR API`?
5. ¿Es `POST /payment/v1.0.0/payments/{transaction_uuid}/confirm` un endpoint vigente o el flujo debe usar únicamente el link `rel=confirm`?
6. ¿Es `complete` idempotente? ¿Qué ocurre si se llama dos veces o si la respuesta se pierde?
7. ¿Los estados `1111..1117` son exhaustivos y cuáles son las transiciones válidas? ¿Existen pagos parciales?
8. ¿Se permiten reembolsos parciales y reversos después de `complete`? ¿Plazos y comisiones?
9. ¿Cómo se correlaciona el retorno del comprador con el pago si `return_url` no incluye `transaction_uuid`? ¿Se puede usar `merchant_op_id` en la URL?
10. ¿Qué reglas aplican a `merchant_op_id` e `invoice_number` (unicidad, longitud, reutilización tras cancelación)?
11. ¿Límites, comisiones, plazo de liquidación a la cuenta comercial y monedas soportadas para CUP?
12. ¿Requiere el comercio IP allowlist o mTLS además de OAuth2? ¿Cómo se rota `consumer_secret`?

---

## 12. Criterios de aceptación globales (Definition of Done)

- [ ] Flujo sandbox completo ejecutado y documentado con fixtures redactadas.
- [ ] Ningún crédito al ledger sin reconsulta de estado final y validación de referencia/importe/moneda/cuenta.
- [ ] Doble callback, pago tardío y pago duplicado manejados sin doble crédito.
- [ ] `complete` ejecutado solo desde servidor y una sola vez por pago confirmado.
- [ ] Producción bloqueada por gate y aprobación explícita; sin QR real en código con `production_enabled=false`.
- [ ] Secretos en gestor; BD y repositorio solo referencias; logs redactados.
- [ ] PHPUnit y CI verdes; tests nuevos para config, cliente, gateway, factory, processor y smoke.
- [ ] Documentación (`enzona-integration.md`, `openapi.yaml`, readiness, runbook) actualizada.
- [ ] Sin payout real hasta respuesta oficial; UI no ofrece una entrega no contratada.
- [ ] Ningún archivo ajeno (branding/docx/`inspect2.cjs`/`nul`/descargas temporales) incluido en los commits.

---

## 13. Siguiente acción inmediata

Ejecutar **E0-01 a E0-05** (registro de comercio, credenciales sandbox, Swagger oficial y preguntas de payout/webhook). Sin esos insumos no se puede validar el contrato real y, por tanto, **no se inicia la implementación**. En paralelo, se puede avanzar con E2-01 a E2-10 contra fixtures, siempre sin activar el método ni tocar producción.

Este documento es la hoja de ruta solicitada; **no se ha modificado código fuente ni configuración**.
