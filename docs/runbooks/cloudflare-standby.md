# Runbook: standby con Cloudflare free + UpCloud secundario — SEDERG_PAY

> Estado: **configuración preparada, no desplegada**. No se han tocado DNS, UpCloud primario ni el entorno productivo.
>
> Checklist de GitHub: `cloudflare/GITHUB_SETUP.md`.

## 1. Arquitectura acordada (plan free)

```text
Internet
  └─ Cloudflare free
       ├─ Pages: sederg-pay.pages.dev (frontend espejo)
       └─ Worker: sederg-pay-api-standby.<subdomain>.workers.dev
            └─ proxy HTTPS con secreto compartido
                 └─ Segundo servidor UpCloud (otra región)
                      ├─ Caddy + PHP/Yii2 (docker compose)
                      ├─ PostgreSQL 17 réplica física
                      ├─ Volumen privado KYC
                      └─ AWS CLI → R2 (dumps + archivos privados)
```

Cloudflare Containers **no se usan**: requieren Workers Paid. El Worker free no
ejecuta PHP ni guarda estado; solo reenvía la petición al API del servidor
secundario con el header `X-Standby-Token`.

### Reglas importantes

- PostgreSQL corre en el servidor UpCloud secundario, nunca en Cloudflare.
- La réplica física es de **solo lectura** hasta que se promueve. No aplicar
  migraciones ni arrancar `rate-updater` antes de la promoción.
- R2 guarda dumps y archivos privados/KYC; no es la data directory de PostgreSQL.
- Sin dominio propio no hay failover DNS: se reconstruye el frontend con otra
  `VITE_API_BASE_URL` apuntando al Worker.
- Evitar split-brain: nunca promover la réplica mientras el primario siga
  aceptando escrituras.

## 2. Requisitos

- Cloudflare plan **Free**: Pages, Workers y R2 alcanzan.
- Token de Cloudflare con `Workers Scripts: Edit`, `Pages: Edit` y
  `Account Settings: Read`. El token actual carece de `Pages: Edit`.
- Segundo servidor UpCloud en otra región, bootstrapeado con
  `deploy/bootstrap-upcloud.sh`.
- Acceso saliente del standby al primario (`5432`) y a R2 (`443`).
- Mismas claves de cifrado/cookies que producción.
- Un secreto aleatorio compartido entre Worker y servidor standby.

## 3. Preparar el primario para replicación

```sql
CREATE ROLE sederg_repl WITH REPLICATION LOGIN PASSWORD 'CAMBIAR';
ALTER SYSTEM SET wal_level = 'replica';
ALTER SYSTEM SET max_wal_senders = 10;
ALTER SYSTEM SET max_replication_slots = 10;
SELECT pg_reload_conf();
```

En `pg_hba.conf`:

```text
host replication sederg_repl <IP_STANDBY>/32 scram-sha-256
```

Recargar PostgreSQL y comprobar que `5432` del primario solo sea alcanzable
desde la IP del standby.

## 4. Inicializar la réplica en el standby

En el servidor secundario, dentro de `~/sederg-pay`:

```bash
PRIMARY_HOST=<IP_PRIMARIO> PRIMARY_PORT=5432 REPL_PASSWORD=<SECRETO> \
  bash cloudflare/standby/upcloud/setup-replica.sh
```

El script recrea el volumen `sederg_postgres_data`, ejecuta `pg_basebackup -R`
y espera a `pg_is_in_recovery() = true`. Verificación manual:

```bash
docker compose -f docker-compose.yml \
  -f docker-compose.production.yml \
  -f cloudflare/standby/upcloud/docker-compose.standby.yml \
  exec -T postgres psql -U sederg_app -d sederg_pay -tAc 'SELECT pg_is_in_recovery();'
```

Debe devolver `t`.

## 5. Desplegar el API en el servidor standby

1. Copiar `cloudflare/standby/upcloud/.env.example` a `.env` y completarlo.
   `SEDERG_STANDBY_TOKEN` debe coincidir con `STANDBY_API_TOKEN` del Worker.
2. Ejecutar Actions → `Deploy API standby to second UpCloud (manual)`, o en el
   servidor:
   ```bash
   cd ~/sederg-pay && bash cloudflare/standby/upcloud/deploy-standby.sh
   ```
3. Verificar desde el propio servidor:
   ```bash
   bash cloudflare/standby/upcloud/verify-standby.sh
   ```

El compose standby desactiva `frontend` y `rate-updater`. Después de promover la
réplica se puede arrancar el scheduler con:

```bash
docker compose -f docker-compose.yml \
  -f docker-compose.production.yml \
  -f cloudflare/standby/upcloud/docker-compose.standby.yml \
  --profile standby-writable up -d rate-updater
```

## 6. Desplegar el Worker proxy

Secretos del Worker (`wrangler secret put` o dashboard):

```bash
cd cloudflare/standby
npx wrangler secret put STANDBY_API_ORIGIN   # https://<host-standby>
npx wrangler secret put STANDBY_API_TOKEN    # igual que SEDERG_STANDBY_TOKEN
npx wrangler deploy --config wrangler.jsonc
```

Actions → `Deploy API standby to Cloudflare (manual)` hace lo mismo sin bajar
secretos al runner. Verificar:

```bash
curl https://sederg-pay-api-standby.<TU_SUBDOMINIO>.workers.dev/__standby/status
curl https://sederg-pay-api-standby.<TU_SUBDOMINIO>.workers.dev/health
```

`/__standby/status` solo informa si los dos secretos están configurados; no
revela sus valores. `/health` se reenvía al servidor standby y responde JSON tras consultar la DB.

Notas de red:

- El Worker elimina `X-Forwarded-*` del cliente y genera `X-Forwarded-For` desde
  `cf-connecting-ip`. Configurar `SEDERG_TRUSTED_PROXIES` con los rangos
  publicados por Cloudflare para que Yii vea la IP real.
- `SEDERG_STANDBY_TOKEN` se valida en `backend/web/index.php`; `/health` queda
  accesible sin token para monitorización.
- `SEDERG_ALLOW_DEV_HEADER_AUTH=0`: no exponer autenticación de desarrollo.

## 7. Frontend Pages

En operación normal, `VITE_API_BASE_URL` apunta al API principal de UpCloud.
Durante un failover se reconstruye con:

```text
VITE_API_BASE_URL=https://sederg-pay-api-standby.<TU_SUBDOMINIO>.workers.dev
CLOUDFLARE_VITE_AUTH_MODE=production
```

Luego Actions → `Deploy frontend to Cloudflare Pages (manual)`. La URL será
`https://sederg-pay.pages.dev`. El token de Cloudflare necesita `Pages: Edit`;
si el proyecto no existe, el workflow lo crea automáticamente.

## 8. R2 y backups

Bucket: `sederg-pay-standby`, con versionado y bloqueo de objetos para `backups/`.
Credenciales S3-compatible en el `.env` del servidor standby.

Backups de base (en el servidor standby):

```bash
R2_PREFIX=backups/standby bash cloudflare/backup-to-r2.sh
```

Archivos privados/KYC (el directorio debe ser visible en el host; si es un
volumen named de Docker, usar un bind mount o `docker cp`):

```bash
PRIVATE_DIR=/ruta/al/private \
  bash cloudflare/standby/upcloud/sync-private-to-r2.sh push
```

En un cambio al standby, invertir con `pull`. El script no usa `--delete` para
evitar pérdidas por sincronizaciones parciales.

## 9. Prueba periódica (sin failover)

1. Comprobar `pg_is_in_recovery() = true` y `pg_stat_wal_receiver`.
2. Verificar `/__standby/status` y `/health` a través del Worker.
3. Probar endpoints **de solo lectura** (cotizaciones, listados, contabilidad)
   con el frontend apuntando al Worker en un entorno de prueba.
4. Comprobar que los backups existen en R2 con su SHA-256.
5. Registrar fecha, resultado y responsable. No promover la réplica.

## 10. Failover (solo con autorización)

1. **Congelar escrituras** en el primario: detener el API principal o poner la
   app en modo solo lectura.
2. Verificar que la réplica alcanzó el LSN del primario:
   ```sql
   SELECT pg_last_wal_receive_lsn(), pg_last_wal_replay_lsn();
   ```
3. Promover la réplica:
   ```bash
   docker compose -f docker-compose.yml \
     -f docker-compose.production.yml \
     -f cloudflare/standby/upcloud/docker-compose.standby.yml \
     exec -T postgres pg_ctl -D /var/lib/postgresql/data/pgdata promote
   ```
4. Confirmar `pg_is_in_recovery() = false` y arrancar `rate-updater` con el
   perfil `standby-writable`.
5. Cambiar `VITE_API_BASE_URL` al Worker y republicar Pages.
6. Validar `/health`, login OIDC, cotización CU→RU, contabilidad y QR/reporte.
7. Dejar el antiguo primario apagado hasta reconstruirlo como nueva réplica.

## 11. Vuelta al primario

1. Detener escrituras en el standby promovido.
2. Reparar/reconstruir el antiguo primario como réplica del nuevo primario.
3. Verificar replicación.
4. Republicar Pages con la URL del API principal.
5. Solo entonces reanudar escrituras en UpCloud.

## 12. Limitaciones conocidas

- Sin dominio propio: URLs `*.workers.dev` y `*.pages.dev`; failover manual.
- Workers free tiene límites de CPU/tiempo: el Worker es solo un proxy delgado.
- No hay Containers: PHP corre en UpCloud, no en Cloudflare.
- La réplica es de solo lectura hasta la promoción.
- `aws s3 sync` no es un filesystem POSIX: no sustituye al volumen privado local.
- Las URLs son públicas; la protección real es OIDC, CORS y el token compartido.
