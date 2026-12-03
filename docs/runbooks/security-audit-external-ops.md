# Auditoría de seguridad — pasos externos/operativos pendientes

Fecha: 2026-12-03. Este documento cubre lo que **no** puede cerrarse solo con cambios en el repo: requiere acceso admin a GitHub/Logto/servidor, credenciales reales, staging aislado o ventana controlada.

## 1) Rotación de secretos (externo, urgente)

**Alcance:** cualquier secreto expuesto en chat/logs/tickets: OIDC client secret, credenciales admin/eval, tokens compartidos.

1. Rotar en Logto el secreto del cliente OIDC usado por SEDERG_PAY; actualizar solo en gestor de secretos y `.env` protegido del servidor.
2. Rotar contraseña/credenciales de cuentas de evaluación/admin compartidas.
3. Revocar tokens/sesiones emitidos con credenciales antiguas si aplica; invalidar sesiones globales elevando `auth_version` solo si es necesario y comunicado.
4. Verificar login OIDC y tradicional en staging antes de prod. No registrar secretos en commits/logs.

## 2) MFA obligatoria para roles privilegiados

Precondiciones: cuentas `admin` y `remittance_manager` con 2FA confirmada, cuenta break-glass sellada/monitorizada.

```bash
# En servidor/staging (lee DB)
docker compose -f docker-compose.yml -f docker-compose.production.yml exec -T backend php yii security/privileged-mfa-status
```

Activación (ventana controlada, tras confirmar salida OK):
1. Enrolar 2FA en cada cuenta privilegiada activa.
2. Crear/verificar cuenta break-glass: credenciales offline, MFA, uso auditado, no uso diario.
3. Configurar `SEDERG_REQUIRE_ADMIN_MFA=1` en `.env`.
4. Reiniciar backend y validar login admin/gestor con 2FA y que cuentas sin 2FA privilegiada sean rechazadas.
5. Rollback: `SEDERG_REQUIRE_ADMIN_MFA=0`, restart, investigar cuenta bloqueada.

## 3) GitHub admin (protección de rama / entorno)

Configurar en GitHub (requiere admin del repo):

- **Branch protection `main`**: requerir PR o al menos requerir status checks; requerir checks de CI (`PHP tests and security`, `Frontend lint/build`, `PostgreSQL migrations and remittance integration`, `Public deployment security checks`, `Deployment config sanity`, etc. según política). Bloquear force-push/delete.
- **Environment `sederg-production`**: required reviewers/approval antes de deploy; limitar secrets al environment.
- **Deploy gate**: `deploy.yml` tiene `environment: sederg-production` y job `security-gate`. Mantener branch protection para que CI sea requerido antes de merge a main.

## 4) Staging aislado + backup/restore + E2E navegador

1. Crear staging con DB, Logto, llaves, KYC y cuentas de prueba separadas de prod.
2. Restaurar backup PostgreSQL + volumen `sederg_private_data`; verificar arranque.
3. Ejecutar smoke: `API_BASE=... FRONTEND_ORIGIN=... ISSUER=... bash scripts/staging-smoke.sh`.
4. Ejecutar matriz navegador (Chromium/Firefox/WebKit) con Playwright/cuentas reales: login tradicional, OIDC ES384, `/me`, mutaciones con CSRF, KYC upload, logout, sesión revocada.
5. Validar PDF corpus real/malformado con qpdf+ClamAV; confirmar fail-closed en despliegue público cuando qpdf falta.
6. Validar concurrencia recovery 2FA y rate limit multi-réplica con Redis compartido.
7. Ensayar backup/restore antes de cambios de alto riesgo.

## 5) Same-site/BFF (arquitectura, alto impacto)

Objetivo: eliminar dependencia de cookies cross-site `SameSite=None`.

- Opción preferida: frontend y API bajo mismo sitio registrable (`app.<dominio>` + `api.<dominio>` o proxy/BFF same-origin).
- Mantener CSRF double-submit + Origin/Referer hasta completar migración.
- Plan: staging con dominio de prueba, validar cookies `SameSite=Lax/Strict` según flujo, probar OIDC callback, CORS, logout, KYC upload, y rollback a configuración cross-site actual.
- No retirar `SameSite=None` antes de validar fallback en todos los navegadores objetivo.

## 6) PostgreSQL ownership/migrador

Estado: app usa `sederg_runtime`; migraciones en deploy usan `sederg_migrator` si está configurado; se otorgó `REFERENCES` en prod. `sederg_app` es bootstrap superuser del contenedor y no puede auto-revocarse.

Ventana controlada recomendada:
1. Backup completo y restauración probada.
2. Conectar como superuser del proveedor/contenedor inicial (no desde la app).
3. Transferir ownership de tablas/secuencias legacy a `sederg_migrator` o rol owner dedicado; revisar `migration` y objetos creados por `sederg_app`.
4. Verificar `deploy/postgres-least-privilege.sql`, migraciones up/down, y runtime sin DDL.
5. Retirar superuser de `sederg_app` solo cuando exista otro superuser controlado y rollback probado.

## 7) Audit chain histórica

- No reescribir historial.
- Baseline forward en prod: `SEDERG_AUDIT_CHAIN_BASELINE_ID=207`; `php yii audit/verify-chain` debe dar OK desde baseline.
- Monitorear nuevas escrituras: cualquier fallo desde baseline es incidente.
- Si se requiere reporte completo, tratar filas pre-baseline como legado no verificable y documentar en evidencia de auditoría.

## 8) Criterio de cierre

Cerrar auditoría solo cuando: secretos rotados; MFA privilegiada activa con break-glass; GitHub branch protection + environment approval activos; staging/backup/restore/E2E navegador aprobados; same-site/BFF o aceptación formal de riesgo cross-site documentada; ownership/migrator resuelto o riesgo aceptado con control compensatorio; audit chain forward verificada desde baseline en monitoreo.
