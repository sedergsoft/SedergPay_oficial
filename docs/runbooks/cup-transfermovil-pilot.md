# Runbook: piloto CUP cerrado con TransferMóvil/ETECSA

Estado: **sandbox únicamente**. Este piloto no acredita RUB ni promete conversión CUP → RUB.

## Objetivo

Permitir que un usuario en Cuba reciba instrucciones de pago CUP por TransferMóvil/ETECSA, que un gestor reporte la recepción y que la remesa avance a `compliance_review` con asiento contable y auditoría.

## Requisitos previos

1. `SEDERG_ACCOUNT_ENCRYPTION_KEY` con al menos 32 caracteres.
2. Cuenta receptora CU/CUP real configurada por un admin:
   - titular literal `SEDERG_PAY`;
   - cuenta de exactamente 16 dígitos;
   - teléfono de confirmación de exactamente 8 dígitos;
   - entorno `sandbox`;
   - método `cu_bank_transfer` asociado.
3. Método `cu_bank_transfer` activo.
4. `SEDERG_AUTH_MODE=development` solo para pruebas; en producción los endpoints de simulación están bloqueados.

## Flujo operativo

1. El usuario crea una cotización `CU → RU`, par `CUP → RUB`.
2. El usuario crea la remesa y solicita depósito con `method_code=cu_bank_transfer`.
3. El backend genera el QR con el formato:
   `TRANSFERMOVIL_ETECSA,TRANSFERENCIA,<cuenta CUP 16 dígitos>,<teléfono 8 dígitos>`.
4. El usuario paga desde TransferMóvil/ETECSA usando la cuenta, el teléfono y la referencia mostrados.
5. El gestor consulta `GET /api/v1/accounting/transfers`.
6. El gestor envía `POST /api/v1/accounting/transfers/<public_id>/received` con:
   - `transfer_number`: número de operación (1–120 caracteres);
   - `amount`: **debe coincidir exactamente** con `expected_amount`;
   - `transfer_date`: fecha válida, no futura.
7. Si el importe no coincide, el backend responde `422` y la orden sigue `pending`.
8. Al aceptarse: depósito `received`, remesa `compliance_review`, evento de estado, asiento `postFundsReceived()` y notificación al remitente.
9. Reports repetidos con el mismo `public_id` son idempotentes y devuelven los datos almacenados.

## Límites de este piloto

- No hay webhook bancario: la confirmación es un reporte humano.
- No se valida automáticamente el comprobante; solo forma, importe y fecha.
- `cu_instant_qr` genera una URI local de prueba `sedergpay-sandbox://...`, no un QR pagable.
- `cu_enzona` sigue inactivo: no hay cliente ni webhook EnZona.
- `PayoutController` usa `provider=simulator`; `create` y `simulate-completion` solo funcionan con `SEDERG_AUTH_MODE=development`.
- Para ofrecer entrega real en RUB hace falta primero un canal regulado de conversión/remesa CUP → RUB.

## Verificación rápida

- Catálogo CU: `GET /api/v1/funding-methods/CU` debe devolver `cu_bank_transfer` solo si hay cuenta activa y compatible.
- Cola operativa: `GET /api/v1/accounting/transfers` debe mostrar el depósito `pending`.
- Reporte con importe distinto: `422`.
- Reporte correcto: `200` con `status=received` y remesa en `compliance_review`.
- Detalle de remesa: conserva snapshot de cuenta, QR, referencia y teléfono aunque la cuenta se desactive después.
