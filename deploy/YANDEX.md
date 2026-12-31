# Runbook — Backend SEDERG_PAY en Yandex Cloud

> **Rama:** `deploy/yandex-cloud`. La rama `main` conserva intacta la versión
> UpCloud a la espera de la activación de aquel servidor. No mezclar cambios
> de despliegue entre ambas ramas sin revisar este runbook.
>
> **Alcance:** desplegar la API Yii2/PHP 8.3 en una VM de Yandex Cloud Compute
> Cloud (Ubuntu 24.04) con HTTPS automático, PostgreSQL 17, Redis, ClamAV,
> Caddy y despliegue continuo desde GitHub Actions. El frontend sigue en
> GitHub Pages y apunta a la API mediante `VITE_API_BASE_URL`.

---

## 1. Arquitectura en Yandex Cloud

```text
GitHub Pages (frontend React)
  https://sedergsoft.github.io/SedergPay_oficial/
            │  fetch + CORS
            ▼
Yandex Cloud Compute Cloud VM (Ubuntu 24.04, ru-central1-a)
  └── Caddy :443  ── Let's Encrypt automático
        ├── backend :8080 (PHP 8.3, Yii2)
        │     ├── postgres :5432   (red interna Docker)
        │     ├── redis    :6379   (red interna Docker)
        │     └── clamav   :3310   (red interna Docker)
        └── volumen sederg-private (adjuntos KYC cifrados)

GitHub Actions (rama deploy/yandex-cloud)
  ──SSH──> rsync + docker compose build/up + yii migrate + verificación
```

Puertos publicados en el Security Group de Yandex Cloud: **22** (solo tu IP),
**80** y **443**. PostgreSQL, Redis, ClamAV y el backend no se publican a
Internet.

Tamaño recomendado para el piloto: **2 vCPU (50–100 %) / 4 GB RAM / 30 GB SSD
de red / IP pública estática**. Opcionalmente se puede empezar con 1 vCPU /
4 GB, pero ClamAV + PostgreSQL + Redis quedan justos.

---

## 2. Crear la VM y la red en Yandex Cloud

1. En la consola de Yandex Cloud, selecciona la carpeta del proyecto y la
   región `ru-central1` (zona `ru-central1-a` o `ru-central1-b`).
2. Crea una red VPC y una subred si no existen (o usa la subred `default`).
3. Reserva una **IP pública estática** en VPC → IP addresses para que el
   dominio no cambie al reiniciar la VM.
4. Crea un **Security Group** con estas reglas de entrada y asígnalo a la VM:

   | Puerto | Origen | Motivo |
   |---|---|---|
   | 22/tcp | tu IP /32 | administración SSH |
   | 80/tcp | 0.0.0.0/0 | validación ACME y redirección a 443 |
   | 443/tcp | 0.0.0.0/0 | API |
   | ICMP | 0.0.0.0/0 | diagnóstico opcional |

   El tráfico saliente puede quedar abierto: la aplicación usa HTTPS (443)
   para YooKassa, Brevo API, Ballerine y OIDC. Yandex Cloud puede bloquear
   puertos SMTP clásicos; por eso `SEDERG_MAIL_TRANSPORT=api` es obligatorio.
5. Crea una instancia de **Compute Cloud**:
   - Imagen: **Ubuntu 24.04 LTS**.
   - Disco de arranque: **network-ssd**, 30 GB (o más si prevés muchos KYC).
   - Recursos: 2 vCPU / 4 GB RAM (o 1 vCPU / 4 GB para pruebas).
   - Red: la subred elegida, IP pública estática reservada y Security Group.
   - Acceso: añade tu clave pública SSH (`~/.ssh/id_ed25519.pub` o la clave
     específica de despliegue). No uses contraseña.
   - Servicio de metadatos: no hace falta habilitar nada especial.

Anota la **IP pública** de la VM: será `YANDEX_DEPLOY_HOST` y la base del
dominio si usas sslip.io.

---

## 3. Bootstrap de la VM

Desde tu máquina, con la IP pública de la VM:

```bash
scp deploy/bootstrap-yandex.sh root@IP_PUBLICA:/root/
ssh root@IP_PUBLICA 'bash /root/bootstrap-yandex.sh'
```

Si la imagen Ubuntu de Yandex Cloud no permite login como `root` por SSH,
entra con el usuario inicial (`ubuntu`) y ejecuta:

```bash
scp deploy/bootstrap-yandex.sh ubuntu@IP_PUBLICA:/tmp/
ssh ubuntu@IP_PUBLICA 'sudo bash /tmp/bootstrap-yandex.sh'
```

El script es idempotente y:

- actualiza Ubuntu;
- crea el usuario `deploy` con sudo;
- copia las claves SSH autorizadas;
- instala Docker Engine + Compose plugin;
- activa `ufw`, `fail2ban` y `unattended-upgrades`;
- añade swap si la RAM es inferior a 3,5 GB;
- crea `~/sederg-pay`.

Después, sal de `root` y trabaja siempre como `deploy`:

```bash
ssh deploy@IP_PUBLICA
```

> El firewall efectivo es el **Security Group de Yandex Cloud**; `ufw` es una
> segunda barrera dentro de la VM.

---

## 4. DNS y TLS

Caddy obtiene y renueva el certificado automáticamente con Let's Encrypt en
cuanto el dominio resuelva a la IP pública y los puertos 80/443 estén abiertos.

### Opción A — sslip.io (rápida, sin DNS propio)

Con IP pública `203.0.113.10`, usa `203-0-113-10.sslip.io`. En
`yandex.env.example` ya hay un ejemplo con esa IP; sustitúyela por la tuya:

```text
API_DOMAIN=203-0-113-10.sslip.io
AUTH_DOMAIN=auth.203-0-113-10.sslip.io
SEDERG_APP_URL=https://203-0-113-10.sslip.io/
SEDERG_CORS_ORIGINS=https://203-0-113-10.sslip.io,https://sedergsoft.github.io
```

Comprueba la resolución:

```bash
dig +short 203-0-113-10.sslip.io
```

> Algunos orígenes (por ejemplo runners de GitHub Actions) pueden ser
> filtrados por el camino hacia `*.sslip.io`; por eso la verificación del
> servidor es interna y la pública es informativa.

> ⚠️ **Hallazgo medido en Yandex Cloud (2026-12-24):** las IPs estáticas
> *reservadas de antemano* en `ru-central1-a` pueden perder paquetes entrantes
> desde ciertos orígenes (solo ~40 % de los nodos de `check-host.net`
> completaban la conexión TCP; los SYN de los demás nunca llegaban a `eth0`).
> Let's Encrypt usa validación multiperspectiva y falla de forma sistemática
> con `During secondary validation / Timeout during connect`. En cambio, una
> IP asignada **automáticamente** por Yandex (rango distinto) respondió
> **20/20** nodos y Caddy emitió ambos certificados en segundos. Si ACME falla
> por timeouts de validación secundaria, comprueba primero la tasa de entrega
> entrante desde varios vantage points (`check-host.net/check-tcp`) y, si el
> problema es la IP, sustituye la NAT 1:1:
>
> ```bash
> yc compute instance remove-one-to-one-nat <VM_ID> --network-interface-index 0
> yc compute instance add-one-to-one-nat <VM_ID> --network-interface-index 0 --nat-ip-version ipv4
> # Convertir la IP dinámica resultante en estática antes de reiniciar la VM:
> yc vpc address update <ADDRESS_ID> --reserved --name sederg-pay-ip-active
> ```
>
> Recuerda actualizar `API_DOMAIN`, `AUTH_DOMAIN`, `SEDERG_APP_URL` y
> `SEDERG_CORS_ORIGINS` en `.env`, `/etc/hosts` y borrar
> `sederg-pay_caddy_data` para forzar un certificado nuevo.

### Opción B — dominio propio o DuckDNS (recomendada para demo)

Crea un registro `A` `api.tudominio.com` (y `auth.tudominio.com` si usas Logto)
apuntando a la IP pública estática de la VM. Ajusta `API_DOMAIN`,
`AUTH_DOMAIN`, `SEDERG_APP_URL`, `SEDERG_CORS_ORIGINS`, `SEDERG_OIDC_*` y
`LOGTO_ENDPOINT` en `.env`.

---

## 5. Variables y secretos

```bash
cd ~/sederg-pay
cp deploy/yandex.env.example .env
chmod 600 .env
nano .env
```

Genera los secretos **en el servidor** (no reutilices los de desarrollo ni
los de UpCloud):

```bash
echo "SEDERG_COOKIE_KEY=$(openssl rand -hex 32)"
echo "SEDERG_PII_KEY=$(openssl rand -hex 32)"
echo "SEDERG_ACCOUNT_ENCRYPTION_KEY=$(openssl rand -base64 32)"
echo "SEDERG_DB_PASSWORD=$(openssl rand -base64 24 | tr -d '/+=')"
```

Valores mínimos a revisar:

| Variable | Valor |
|---|---|
| `API_DOMAIN` | dominio que resuelve a la IP de Yandex Cloud |
| `TLS_EMAIL` | tu correo real (Let's Encrypt avisa aquí) |
| `SEDERG_DB_DSN` | `pgsql:host=postgres;port=5432;dbname=sederg_pay` |
| `SEDERG_CORS_ORIGINS` | `https://<API_DOMAIN>,https://sedergsoft.github.io` |
| `SEDERG_APP_URL` | `https://<API_DOMAIN>/` |
| `SEDERG_TRUSTED_PROXIES` | `172.16.0.0/12` (subred Docker) |
| `SEDERG_MAIL_TRANSPORT` | `api` con Brevo por HTTPS 443 |
| `SEDERG_AUTH_MODE` | `production` en piloto real (nunca `development`) |
| `SEDERG_KYC_REQUIRED` | `1` en piloto (exige ClamAV) |
| `SEDERG_REDIS_HOST` | vacío para FileCache con la imagen actual |

Para YooKassa: cuando pases a producción, añade la **IP pública nueva de
Yandex Cloud** a la allowlist de webhooks de YooKassa (la de UpCloud ya no
aplica) y ejecuta `php yii payments/check-yookassa --probe=1` dentro del
contenedor.

---

## 6. Despliegue manual inicial

Desde tu máquina, sincroniza la rama y ejecuta el despliegue en la VM:

```bash
rsync -az --delete \
  --exclude '.git/' --exclude '.github/' \
  --exclude 'frontend/node_modules/' --exclude 'frontend/dist/' \
  --exclude 'backend/vendor/' --exclude 'backend/runtime/' \
  --exclude 'docs/' --exclude '*.docx' --exclude '.env' --exclude '*.log' \
  -e ssh ./ deploy@IP_PUBLICA:~/sederg-pay/
```

Entra por SSH y ejecuta:

```bash
cd ~/sederg-pay
bash deploy/deploy-yandex.sh
bash deploy/verify-yandex.sh
```

El script construye la imagen, levanta PostgreSQL y ClamAV, aplica
migraciones, arranca backend + Caddy + `rate-updater`, instala el cron de
conciliación de YooKassa e intenta revertir automáticamente si falla.

---

## 7. Despliegue continuo (GitHub Actions)

El workflow es `.github/workflows/deploy-yandex.yml` y solo se dispara con
push a `deploy/yandex-cloud` (rutas de backend, compose o deploy) o manualmente
(`workflow_dispatch`). No sustituye ni modifica el workflow de UpCloud.

En GitHub → Settings → Secrets and variables → Actions:

**Secrets** (pueden estar en el environment `sederg-yandex` o en el repo):

| Secret | Contenido |
|---|---|
| `YANDEX_DEPLOY_HOST` | IP pública de la VM |
| `YANDEX_DEPLOY_USER` | `deploy` |
| `YANDEX_DEPLOY_SSH_KEY` | clave privada SSH de despliegue |
| `YANDEX_DEPLOY_KNOWN_HOSTS` | salida de `ssh-keyscan` de la IP |
| `YANDEX_DEPLOY_ENV` | contenido completo del `.env` de Yandex |

**Variables:**

| Variable | Valor |
|---|---|
| `YANDEX_VM_DEPLOY` | `true` para activar el job de despliegue |

El workflow ejecuta el gate de seguridad, comprueba conectividad, sincroniza,
restaura `.env` (opcional), ejecuta `deploy/deploy-yandex.sh` y verifica con
`deploy/verify-yandex.sh`.

---

## 8. Apuntar el frontend a la API de Yandex

El frontend en `main` sigue apuntando por defecto a la API de UpCloud para
no romper esa versión. Para usar Yandex Cloud:

1. En GitHub → Settings → Secrets and variables → Actions → Variables,
   define `VITE_API_BASE_URL=https://<API_DOMAIN>`.
2. Lanza manualmente el workflow **Deploy frontend to GitHub Pages**
   (rama `main`).
3. Verifica que la SPA llama a la API de Yandex y que el login/OIDC y CORS
   funcionan.

Si más adelante quieres volver a UpCloud, restaura `VITE_API_BASE_URL` a
`https://5-22-219-30.sslip.io` y relanza el workflow del frontend.

---

## 9. Operación, backups y rollback

- Logs: `docker compose -f docker-compose.yml -f docker-compose.production.yml logs -f backend caddy`.
- Backups de PostgreSQL: `bash deploy/backup-postgres.sh` y
  `bash deploy/backup-postgres-encrypted.sh --keep 30`.
- En Yandex Cloud, además de los backups dentro de la VM, programa
  **snapshots** del disco (o copia los dumps cifrados a Object Storage) desde
  la consola de Yandex Cloud.
- Rollback de aplicación: el propio `deploy-yandex.sh` etiqueta la imagen
  anterior como `:rollback` y revierte si falla la salud.
- Rollback de proveedor: el despliegue de UpCloud en `main` queda intacto;
  cambiar de vuelta solo requiere restaurar el puntero del frontend.

---

## 10. Estado del despliegue (31/12/2026)

- VM `fhmb4fvkc9ij0jt6s23r` (Ubuntu 24.04, 2 vCPU / 4 GB / SSD 30 GB,
  `ru-central1-a`, IP interna `10.128.0.30`), Security Group
  `enpbhs77d1gh8u44n4bo`.
- IP pública estática `51.250.3.14` (`sederg-pay-ip-active`,
  `e9b9f5jus78039va12ju`), dominio `https://51-250-3-14.sslip.io` (solo API:
  `/api/*` y `/health`). URL pública única del SPA:
  `https://sedergsoft.github.io/SedergPay_oficial/`; `SEDERG_APP_URL` apunta
  ahí y Caddy redirige cualquier otra ruta de `API_DOMAIN` a Pages conservando
  path y query.
- `https://51-250-3-14.sslip.io/health` responde
  `{"status":"ok","service":"sederg-pay-api"}` con certificado válido de
  Let's Encrypt (también para `auth.51-250-3-14.sslip.io`); Caddy renueva
  automáticamente.
- Activos y saludables: `caddy`, `frontend`, `backend`, `rate-updater`,
  `postgres`, `redis`, `clamav`, `logto`. `bash deploy/verify-yandex.sh` pasa.
- Logto 1.46.0 autoalojado: base de datos `logto` en PostgreSQL con rol
  `CREATEROLE`, upstream `logto:3001` detrás de Caddy en
  `https://auth.51-250-3-14.sslip.io`; discovery en
  `/oidc/.well-known/openid-configuration` y JWKS ES384 en `/oidc/jwks`.
  `deploy/deploy-yandex.sh` y `deploy/verify-yandex.sh` incluyen
  `docker-compose.logto.yml`.
- SSH en la VM: `ssh.service` activo con `/etc/tmpfiles.d/sshd.conf` para
  recrear `/run/sshd` en cada arranque (sin ese directorio, `ssh.socket`
  aceptaba el TCP pero `sshd` no llegaba a enviar el banner). El Security
  Group permite TCP/22 solo con autenticación por clave (`fail2ban` activo)
  para que los runners de GitHub Actions puedan desplegar; TCP/80 y TCP/443
  abiertos.
- GitHub Actions: variables `VITE_API_BASE_URL=https://51-250-3-14.sslip.io`,
  `VITE_AUTH_MODE=hybrid`, `YANDEX_VM_DEPLOY=true`, y secrets
  `YANDEX_DEPLOY_HOST`, `YANDEX_DEPLOY_USER`, `YANDEX_DEPLOY_SSH_KEY`,
  `YANDEX_DEPLOY_KNOWN_HOSTS`. `YANDEX_DEPLOY_ENV` se deja vacío a
  propósito: el workflow conserva el `.env` del servidor.
- Pendientes que requieren credenciales o decisión externa:
  1. **Logto / corte OIDC:** aplicación Traditional Web `SEDERG_PAY`
     (`fhxsvj6mnko9h41lppewp`) creada en Logto con redirect URI
     `https://51-250-3-14.sslip.io/api/v1/auth/oidc/callback`;
     `SEDERG_OIDC_ISSUER`, `SEDERG_OIDC_AUDIENCE`, `SEDERG_OIDC_JWKS_URI`,
     `SEDERG_OIDC_CLIENT_ID`, `SEDERG_OIDC_CLIENT_SECRET` y
     `SEDERG_OIDC_REDIRECT_URI` ya están en `.env`. Cuenta admin de Logto
     `sederg_admin` creada por túnel SSH. Cuenta de evaluación
     `admin@sederg.test` creada en `sederg_pay.users` con email verificado y
     vinculada por login OIDC real a Logto (`oidc_subject=qlmrrfghzz6l`).
     `bash deploy/oidc-cutover-preflight.sh` devuelve **listo para el corte**
     (solo quedan avisos de `VITE_AUTH_MODE` y algoritmo ES384). Pendiente
     decisión de ventana para pasar `SEDERG_AUTH_MODE=production` y publicar
     el frontend con `VITE_AUTH_MODE=production`.
     La cuenta de evaluación debe rotarse antes de operar con clientes reales.
  2. **Brevo:** correo configurado con SMTP (`smtp-relay.brevo.com:2525`,
     TLS, remitente `sederg01@gmail.com`) y login SMTP verificado desde la
     VM. La clave API de Brevo encontrada en sesiones anteriores devuelve
     401, por lo que el transporte queda en `SEDERG_MAIL_TRANSPORT=smtp`.
  3. **YooKassa:** configurada tienda de pruebas (`YOOKASSA_SHOP_ID=1540253`,
     clave `test_`, `YOOKASSA_ENVIRONMENT=sandbox`) validada contra la API.
     Pendiente credenciales `live`, `YOOKASSA_ENVIRONMENT=production` y
     añadir `51.250.3.14` a la allowlist de webhooks.
  4. **Dominio propio (opcional):** para no depender de `sslip.io` ni de la
     IP, apuntar un dominio propio a `51.250.3.14` y actualizar los dominios
     en `.env`, `/etc/hosts`, Caddy y `VITE_API_BASE_URL`.
- Limpieza realizada: bucket de bootstrap, snapshots temporales, IP de
  prueba y artefactos de diagnóstico eliminados; contraseña temporal de
  `root` bloqueada al cerrar la sesión de recuperación.
