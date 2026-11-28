# Standby de API en Cloudflare — SEDERG_PAY

Esta carpeta contiene la configuración preparada, **no desplegada**, para un standby completo del API en Cloudflare.

## Qué incluye

- Worker `sederg-pay-api-standby` con URL `workers.dev` (sin dominio propio).
- Container con la imagen PHP/Yii2 del backend y ClamAV embebido.
- PostgreSQL **fuera** del Container: réplica en otra región de UpCloud.
- R2 montado por FUSE para archivos privados/KYC (no para la base de datos).
- Secretos del Worker inyectados al Container al arrancar.
- Health check real que arranca el Container y valida `/health` del backend.

## Requisitos previos

- Plan **Workers Paid** (Cloudflare Containers).
- Token de Cloudflare con permisos de Workers, Pages, R2 y Account Settings.
- Réplica PostgreSQL en otra región de UpCloud.
- Variables y secretos configurados según `docs/runbooks/cloudflare-standby.md`.

## Comandos

```bash
cd cloudflare/standby
npm install

# Reemplazar primero los placeholders de wrangler.jsonc.
npx wrangler secret put SEDERG_DB_DSN
npx wrangler secret put SEDERG_DB_PASSWORD
npx wrangler secret put SEDERG_COOKIE_KEY
npx wrangler secret put SEDERG_PII_KEY
npx wrangler secret put SEDERG_ACCOUNT_ENCRYPTION_KEY
npx wrangler secret put SEDERG_MAIL_API_KEY
npx wrangler secret put YOOKASSA_SECRET_KEY
npx wrangler secret put AWS_ACCESS_KEY_ID
npx wrangler secret put AWS_SECRET_ACCESS_KEY

npx wrangler deploy
```

Verificación mínima:

```bash
curl https://sederg-pay-api-standby.<TU_SUBDOMINIO>.workers.dev/__standby/status
curl https://sederg-pay-api-standby.<TU_SUBDOMINIO>.workers.dev/health
```

El runbook completo está en `docs/runbooks/cloudflare-standby.md`.
