# Módulo de contabilidad

Control del dinero que entra y sale de la plataforma. Hay dos cuentas de efectivo
(`accounting-cash-rub` y `accounting-cash-cup`), una cuenta de comisiones por
moneda (`accounting-commission-rub` / `accounting-commission-cup`) y dos cuentas
internas de liquidación/conversión (`accounting-clearing-rub` /
`accounting-clearing-cup`) que sirven de contrapartida en el ledger de doble
partida.

## Reglas de asiento

Los importes son los guardados en la remesa (snapshot de la cotización), con
`DECIMAL(20,2)` y BCMath. El tipo de cambio aplicado es `remittances.exchange_rate`.

### `add_to_send` (comisión en la moneda de origen)

Al **recibir el dinero del remitente**:

| Cuenta | Dirección | Importe |
| --- | --- | --- |
| Cuenta de efectivo de origen | debe | `send_amount` |
| Cuenta de comisión de origen | debe | `fee_amount` |
| Liquidación de origen | haber | `send_amount + fee_amount` (= `total_debit_amount`) |

Al **entregar el dinero al beneficiario**:

| Cuenta | Dirección | Importe |
| --- | --- | --- |
| Cuenta de efectivo de destino | haber | `receive_amount` |
| Liquidación de destino | debe | `receive_amount` |

### `deduct_from_receive` (comisión en la moneda de destino)

Al recibir el dinero: debe en efectivo de origen por `send_amount`, haber en
liquidación de origen por el mismo importe.

Al entregar: haber en efectivo de destino por `receive_amount + fee_amount`,
debe en comisión de destino por `fee_amount` y debe en liquidación de destino
por `receive_amount`.

## Depósitos en cuentas de la empresa

`POST /api/v1/accounting/deposits` registra dinero que entra desde fuera de la
plataforma. Se puede depositar en `accounting-cash-rub`, `accounting-cash-cup`,
`accounting-commission-rub` o `accounting-commission-cup`.

| Cuenta | Dirección | Importe |
| --- | --- | --- |
| Cuenta elegida | debe | `amount` |
| Cuenta de capital de la misma moneda | haber | `amount` |

La contrapartida son las cuentas `accounting-capital-rub` /
`accounting-capital-cup` (tipo `equity`). Cada depósito crea un asiento en el
ledger, una fila en `accounting_deposits` y una entrada en `audit_logs`, todo en
la misma transacción.

## Saldos totales

`GET /api/v1/accounting/overview` devuelve:

- `accounts`: saldo por cuenta;
- `balances`: atajos para las seis cuentas operativas;
- `totals`: total por moneda (efectivo + comisiones) y detalle por tipo de cuenta;
- `consolidated`: total general equivalente en RUB usando el último tipo de
  cambio CUP/RUB almacenado (puede ser `null` si no hay tasa);
- `deposits`: últimos depósitos registrados.

Las cuentas de liquidación se muestran por separado porque son contrapartidas
de la conversión, no dinero disponible de la empresa.

## Cancelación, rechazo o reembolso

`AccountingRepository::reverseAll()` crea un asiento inverso por cada asiento
vigente de la remesa y marca el original como `reversed`. Se invoca desde:

- rechazo de cumplimiento (`ComplianceRepository`),
- cancelación automática por vencimiento (`RemittanceExpiryService`),
- reembolso de YooKassa (`YooKassaWebhookProcessor`).

Los asientos se crean dentro de la misma transacción que el evento de negocio,
por lo que no puede quedar dinero contabilizado sin su operación real.

## Acceso

- `admin`: acceso total al módulo y a la administración.
- `remittance_manager`: ve saldos, movimientos y cola de auditoría; puede marcar
  remesas para revisión y añadir notas, pero no modificar tasas, comisiones ni
  estados.

El rol se asigna desde Administración → Usuarios (`PUT /api/v1/admin/users/<id>/role`).

## Endpoints

| Método | Ruta | Uso |
| --- | --- | --- |
| GET | `/api/v1/accounting/overview` | Saldos de todas las cuentas y totales |
| POST | `/api/v1/accounting/deposits` | Depositar dinero en una cuenta de la empresa |
| GET | `/api/v1/accounting/movements` | Asientos con filtros `event_type`, `remittance`, `from`, `to` (`deposit` incluido) |
| GET | `/api/v1/accounting/audit` | Remesas, marcas y notas de auditoría |
| POST | `/api/v1/accounting/audit/notes` | Añadir nota |
| POST | `/api/v1/accounting/audit/flag` | Marcar para revisión |
| POST | `/api/v1/accounting/audit/unflag` | Quitar marca |

Migraciones: `m261127_000021_create_accounting_module.php` y
`m261127_000022_add_accounting_deposits.php` (ambas reversibles).
