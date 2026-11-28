# Frontend espejo en Cloudflare Pages — SEDERG_PAY

La SPA ya es compatible con Cloudflare Pages: Vite genera `dist/` con `npm run build`.

## Configuración del proyecto (dashboard o `wrangler pages`)

| Campo | Valor |
|---|---|
| Proyecto | `sederg-pay` |
| Root directory | `frontend` |
| Build command | `npm run build` |
| Build output directory | `dist` |
| Node version | 22 |
| Production branch | `main` |

## Variables de build

| Variable | Valor normal | Valor durante failover |
|---|---|---|
| `VITE_API_BASE_URL` | API principal de UpCloud | URL `workers.dev` del standby |
| `VITE_AUTH_MODE` | `production` | `production` |
| `VITE_UI_PREVIEW` | sin configurar | sin configurar |

Sin dominio propio, la URL será `https://sederg-pay.pages.dev`. No hay failover DNS: el cambio de API se hace reconstruyendo el frontend con otro `VITE_API_BASE_URL`. Con el plan free, el API standby se publica mediante un Worker proxy gratuito; ver `docs/runbooks/cloudflare-standby.md`.

El workflow manual `Deploy frontend to Cloudflare Pages (manual)` publica el frontend cuando se le da ejecutar.
