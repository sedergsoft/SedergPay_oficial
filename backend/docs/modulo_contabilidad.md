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
| GET | `/api/v1/accounting/overview` | Saldos de todas las cuentas |
| GET | `/api/v1/accounting/movements` | Asientos con filtros `event_type`, `remittance`, `from`, `to` |
| GET | `/api/v1/accounting/audit` | Remesas, marcas y notas de auditoría |
| POST | `/api/v1/accounting/audit/notes` | Añadir nota |
| POST | `/api/v1/accounting/audit/flag` | Marcar para revisión |
| POST | `/api/v1/accounting/audit/unflag` | Quitar marca |

Migración: `m261127_000021_create_accounting_module.php` (reversible).
