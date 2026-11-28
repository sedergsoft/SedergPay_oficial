# Configuración necesaria en GitHub — standby con plan free

## Arquitectura resumida

```text
Navegador → Cloudflare Pages (sederg-pay.pages.dev)
          → Worker free (sederg-pay-api-standby.<subdomain>.workers.dev)
          → API PHP/Yii2 en segundo servidor UpCloud (otra región)
          → PostgreSQL réplica + volumen privado, backups en R2
```

Cloudflare Containers **no se usan**: requieren Workers Paid. El Worker free solo
hace de proxy y no almacena estado.

## 1. Secrets del repositorio (para los workflows de Cloudflare)

En `Settings → Secrets and variables → Actions → Secrets`:

| Nombre | Uso |
|---|---|
| `CLOUDFLARE_API_TOKEN` | Autenticación de Wrangler en los workflows |
| `CLOUDFLARE_ACCOUNT_ID` | Cuenta de Cloudflare |

Permisos mínimos del token:

- `Workers Scripts: Edit`
- `Pages: Edit` — **el token actual no lo tiene**; sin esto falla el proyecto Pages
- `R2: Edit` si se quiere gestionar el bucket desde GitHub; no es obligatorio para el Worker
- `Account Settings: Read`

No se necesitan permisos de DNS ni Workers Paid mientras no haya dominio propio.

## 2. Variables del repositorio

En `Settings → Secrets and variables → Actions → Variables`:

| Nombre | Valor normal | Valor durante failover |
|---|---|---|
| `VITE_API_BASE_URL` | `https://5-22-219-30.sslip.io` | `https://sederg-pay-api-standby.<TU_SUBDOMINIO>.workers.dev` |
| `CLOUDFLARE_VITE_AUTH_MODE` | sin configurar (default `production`) | `production` |

> El workflow de Pages **no usa** `VITE_AUTH_MODE` del repo (está en `development` para GitHub Pages). El standby siempre compila en modo `production`.

## 3. Secretos del Worker

No son GitHub Secrets. Se configuran en Cloudflare Dashboard → Worker
`sederg-pay-api-standby` → Settings → Variables and Secrets **después del primer
despliegue** (Wrangler no permite `secret put` en un Worker que aún no existe):

```bash
cd cloudflare/standby
npx wrangler secret put STANDBY_API_ORIGIN
npx wrangler secret put STANDBY_API_TOKEN
```

| Secreto | Valor |
|---|---|
| `STANDBY_API_ORIGIN` | URL HTTPS pública del API en el servidor UpCloud secundario, sin ruta ni credenciales. Ej.: `https://5-22-219-31.sslip.io` |
| `STANDBY_API_TOKEN` | Valor aleatorio compartido con el servidor standby |

También se pueden cargar para desarrollo local con `wrangler dev` desde
`cloudflare/standby/.dev.vars` (copia de `.dev.vars.example`, nunca commitear).

El Worker no necesita DSN, claves cifrado, OIDC, YooKassa ni credenciales R2:
todos esos valores viven en el `.env` del servidor UpCloud secundario.

## 4. Secrets para el servidor UpCloud secundario

El workflow manual `Deploy API standby to second UpCloud (manual)` usa:

| Nombre | Uso |
|---|---|
| `STANDBY_DEPLOY_HOST` | IP/host del servidor standby |
| `STANDBY_DEPLOY_USER` | Usuario SSH (normalmente `deploy`) |
| `STANDBY_DEPLOY_SSH_KEY` | Clave privada SSH |
| `STANDBY_DEPLOY_SSH_KNOWN_HOSTS` | Entrada `known_hosts` del servidor |
| `STANDBY_DEPLOY_ENV` | Contenido completo de `~/sederg-pay/.env` del standby |

Plantilla de ese `.env`: `cloudflare/standby/upcloud/.env.example`. Debe incluir
`SEDERG_STANDBY_TOKEN` con el **mismo valor** que `STANDBY_API_TOKEN` del Worker.

Usar las mismas claves de cifrado/cookies que producción (`SEDERG_COOKIE_KEY`,
`SEDERG_PII_KEY`, `SEDERG_ACCOUNT_ENCRYPTION_KEY`) para poder leer datos cifrados.

## 5. Orden de despliegue

1. En el primario crear el rol de replicación y permitir la IP del standby
   (ver `docs/runbooks/cloudflare-standby.md`).
2. En el standby ejecutar `cloudflare/standby/upcloud/setup-replica.sh` con
   `PRIMARY_HOST` y `REPL_PASSWORD`. Esto **no promueve** la réplica.
3. Actions → `Deploy API standby to second UpCloud (manual)` → Run workflow.
4. Actions → `Deploy API standby to Cloudflare (manual)` → Run workflow.
5. Verificar:
   ```bash
   curl https://sederg-pay-api-standby.<TU_SUBDOMINIO>.workers.dev/__standby/status
   curl https://sederg-pay-api-standby.<TU_SUBDOMINIO>.workers.dev/health
   ```
6. Solo durante un failover autorizado, cambiar `VITE_API_BASE_URL` a la URL del
   Worker y ejecutar `Deploy frontend to Cloudflare Pages (manual)`.

No se toca DNS, UpCloud primario ni GitHub Pages en este proceso.
