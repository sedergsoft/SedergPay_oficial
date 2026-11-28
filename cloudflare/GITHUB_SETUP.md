# Configuración necesaria en GitHub — despliegue Cloudflare

## 1. Secrets del repositorio

En `Settings → Secrets and variables → Actions → Secrets`:

| Nombre | Uso |
|---|---|
| `CLOUDFLARE_API_TOKEN` | Autenticación de Wrangler en los workflows |
| `CLOUDFLARE_ACCOUNT_ID` | Cuenta de Cloudflare |

Permisos mínimos sugeridos para el token:

- `Workers Scripts: Edit`
- `Workers Containers: Edit` (o `Workers: Edit` según el dashboard)
- `Pages: Edit`
- `R2: Edit`
- `Account Settings: Read`

No se necesitan permisos de DNS porque todavía no hay dominio propio.

## 2. Variables del repositorio

En `Settings → Secrets and variables → Actions → Variables`:

| Nombre | Valor normal | Valor durante failover |
|---|---|---|
| `VITE_API_BASE_URL` | `https://5-22-219-30.sslip.io` | `https://sederg-pay-api-standby.<TU_SUBDOMINIO>.workers.dev` |
| `CLOUDFLARE_VITE_AUTH_MODE` | sin configurar (por defecto `production`) | `production` |

> El workflow de Cloudflare Pages **no usa** `VITE_AUTH_MODE` del repo porque esa variable está en `development` para GitHub Pages. El standby siempre compila en modo `production`.

## 3. Placeholders en `wrangler.jsonc`

Antes de ejecutar el workflow del API, reemplazar en `cloudflare/standby/wrangler.jsonc`:

- `R2_ACCOUNT_ID`
- `SEDERG_CORS_ORIGINS` / `SEDERG_APP_URL` si el nombre del proyecto Pages cambia.

`SEDERG_OIDC_ISSUER`, `SEDERG_OIDC_JWKS_URI` y `YOOKASSA_SHOP_ID` ya no son placeholders: se configuran como secretos del Worker. El workflow falla si quedan `REPLACE_WITH_*`.

## 4. Secretos del Worker (no son GitHub Secrets)

Configurarlos en Cloudflare Dashboard → Worker `sederg-pay-api-standby` → Settings → Variables and Secrets, o localmente:

```bash
cd cloudflare/standby
export CLOUDFLARE_API_TOKEN="..."
export CLOUDFLARE_ACCOUNT_ID="..."

npx wrangler secret put SEDERG_DB_DSN
npx wrangler secret put SEDERG_DB_PASSWORD
npx wrangler secret put SEDERG_COOKIE_KEY
npx wrangler secret put SEDERG_PII_KEY
npx wrangler secret put SEDERG_ACCOUNT_ENCRYPTION_KEY
npx wrangler secret put SEDERG_OIDC_ISSUER
npx wrangler secret put SEDERG_OIDC_JWKS_URI
npx wrangler secret put SEDERG_MAIL_API_KEY
npx wrangler secret put YOOKASSA_SHOP_ID
npx wrangler secret put YOOKASSA_SECRET_KEY
npx wrangler secret put AWS_ACCESS_KEY_ID
npx wrangler secret put AWS_SECRET_ACCESS_KEY
```

Usar las mismas claves de cifrado/cookies que producción.

## 5. Ejecutar

1. `Deploy API standby to Cloudflare (manual)` — Actions →Run workflow.
2. Verificar `/__standby/status` y `/health`.
3. `Deploy frontend to Cloudflare Pages (manual)` — Actions → Run workflow.

El runbook operativo está en `docs/runbooks/cloudflare-standby.md`.
