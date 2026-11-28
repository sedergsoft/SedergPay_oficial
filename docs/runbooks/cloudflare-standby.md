# Runbook: standby completo en Cloudflare — SEDERG_PAY

> Estado: **configuración preparada, no desplegada**. No se han tocado DNS, UpCloud ni el entorno productivo.
>
> Checklist de GitHub: `cloudflare/GITHUB_SETUP.md`.

## 1. Arquitectura acordada

```text
Internet
  └─ Cloudflare Workers/Pages (URLs *.workers.dev / *.pages.dev; sin dominio propio aún)
       ├─ Frontend espejo: Cloudflare Pages (sederg-pay)
       └─ API standby: Worker sederg-pay-api-standby
            └─ Cloudflare Container con PHP/Yii2
                 ├─ PostgreSQL réplica en OTRA REGIÓN de UpCloud
                 └─ R2 montado por FUSE para archivos privados/KYC
```

### Reglas importantes

- **PostgreSQL no se ejecuta dentro del Container.** El disco de Cloudflare Containers es efímero; al dormir o reiniciarse se pierde. Los snapshots son inmutables y R2/FUSE no es adecuado como data directory de PostgreSQL.
- El Container es solamente la capa PHP/Yii2. Se conecta a una réplica PostgreSQL real en UpCloud.
- R2/FUSE se usa solo para archivos privados/KYC y backups, nunca para datos de la base.
- Sin dominio propio no existe failover DNS automático. El cambio se hace reconstruyendo el frontend con otra `VITE_API_BASE_URL`. Cuando haya dominio, se podrá añadir health check y failover DNS.
- El standby es **escribible**, por eso hay que evitar split-brain: nunca promover la réplica mientras el primario siga aceptando escrituras.

## 2. Requisitos

- Cloudflare **Workers Paid** (necesario para Containers).
- Token de Cloudflare con Workers, Pages, R2 y Account Settings.
- API token guardado como secreto de GitHub `CLOUDFLARE_API_TOKEN` y `CLOUDFLARE_ACCOUNT_ID` si se usan los workflows manuales.
- Segundo servidor UpCloud en otra región con PostgreSQL 17 y espacio para la réplica.
- Conectividad saliente del Container hacia la IP de la réplica (p. ej. `5432`) y hacia R2 (`443`).
- Mismas claves de cifrado que producción (`SEDERG_PII_KEY`, `SEDERG_ACCOUNT_ENCRYPTION_KEY`) o los datos cifrados no serán legibles.

## 3. Réplica PostgreSQL en otra región de UpCloud

### 3.1 En el primario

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

Recargar PostgreSQL y comprobar que el puerto `5432` del primario solo sea alcanzable desde la IP del standby.

### 3.2 En el standby (otra región)

```bash
sudo systemctl stop postgresql
sudo rm -rf /var/lib/postgresql/17/main/*
sudo -u postgres pg_basebackup \
  -h <IP_PRIMARIO> -p 5432 -U sederg_repl \
  -D /var/lib/postgresql/17/main -Fp -Xs -P -R
sudo chown -R postgres:postgres /var/lib/postgresql/17/main
sudo chmod 700 /var/lib/postgresql/17/main
sudo systemctl start postgresql
```

Si la base está en Docker Compose, adaptar `pg_basebackup` con `docker compose exec -T postgres ...` y un volumen separado en el segundo servidor.

### 3.3 Verificación

```sql
SELECT status, receive_start_lsn, latest_end_lsn
FROM pg_stat_wal_receiver;

SELECT pg_is_in_recovery();
```

`pg_is_in_recovery()` debe devolver `true` en el standby.

## 4. R2

1. Crear bucket: `sederg-pay-standby`.
2. Habilitar versionado y, si la política lo permite, bloqueo de objetos para `backups/`.
3. Crear API token con permisos **Object Read & Write** sobre ese bucket.
4. El Container monta el bucket completo en `/var/lib/sederg-private`; la aplicación usa el subdirectorio `private/`. Los dumps van en `backups/`.

> El token de R2 da acceso a todo el bucket. No reuse credenciales de producción con permisos más amplios de lo necesario.

## 5. Variables y secretos del Worker

Editar `cloudflare/standby/wrangler.jsonc` y reemplazar todos los `REPLACE_WITH_*`:

- `R2_ACCOUNT_ID`
- `SEDERG_CORS_ORIGINS` debe incluir `https://sederg-pay.pages.dev` y cualquier otro origen frontend permitido.
- `SEDERG_APP_URL` debe apuntar al frontend espejo.

`SEDERG_OIDC_ISSUER`, `SEDERG_OIDC_JWKS_URI` y `YOOKASSA_SHOP_ID` se entregan como secretos del Worker, no como vars.

Secretos:

```bash
cd cloudflare/standby
npm install

npx wrangler secret put SEDERG_DB_DSN
# pgsql:host=<IP_STANDBY>;port=5432;dbname=sederg_pay;sslmode=require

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

Notas:

- Usar las **mismas** claves de cifrado/cookies que producción para poder leer datos cifrados y sesiones.
- `SEDERG_ALLOW_DEV_HEADER_AUTH=0`: no exponer autenticación de desarrollo en una URL pública.
- ClamAV corre **dentro** del mismo Container (`127.0.0.1:3310`); no hace falta el servicio `clamav` de Compose. Las firmas se descargan al arrancar si el disco efímero no las trae.
- Configurar `SEDERG_TRUSTED_PROXIES` con los rangos/IPs reales del proxy para que el allowlist de YooKassa y el rate limit vean la IP correcta.
- Cambiar un secreto no cambia el proceso ya arrancado; el Container lo leerá en el próximo arranque. Para aplicarlo de inmediato, esperar al inactivity timeout o reiniciar el Container desde el dashboard.

## 6. Despliegue

```bash
cd cloudflare/standby
npx wrangler deploy
```

El primer despliegue puede tardar varios minutos mientras se construye/sube la imagen. Verificar:

```bash
npx wrangler containers list
npx wrangler containers images list
```

Probar:

```bash
curl https://sederg-pay-api-standby.<TU_SUBDOMINIO>.workers.dev/__standby/status
curl https://sederg-pay-api-standby.<TU_SUBDOMINIO>.workers.dev/health
```

`/health` arranca el Container, espera a que monte R2, a que ClamAV esté listo y a que Yii responda. Si falla el montaje R2 o ClamAV, el Container termina y el health check no pasa. Si la primera descarga de firmas tarda más que el timeout del health check, repetir la llamada: el arranque continúa en segundo plano.

## 7. Frontend Pages

Configuración en `cloudflare/pages/README.md`. En operación normal, `VITE_API_BASE_URL` apunta al API principal de UpCloud. Durante un failover se reconstruye con:

```text
VITE_API_BASE_URL=https://sederg-pay-api-standby.<TU_SUBDOMINIO>.workers.dev
VITE_AUTH_MODE=production
```

También existe el workflow manual `.github/workflows/deploy-cloudflare-pages.yml`.

## 8. Backups a R2

En el servidor UpCloud:

```bash
R2_ACCOUNT_ID=... \
R2_BUCKET_NAME=sederg-pay-standby \
AWS_ACCESS_KEY_ID=... \
AWS_SECRET_ACCESS_KEY=... \
bash cloudflare/backup-to-r2.sh
```

El script genera/cifra el dump con los scripts existentes, calcula SHA-256 y sube ambos objetos a `s3://<bucket>/backups/`. Programarlo con cron/systemd timer según la política de retención.

## 9. Prueba periódica del standby (sin failover)

1. Verificar réplica al día (`pg_stat_wal_receiver`).
2. Ejecutar los smoke tests de API contra la URL `workers.dev` con datos de prueba.
3. Comprobar que `ledger_entries` sigue balanceado y que el QR/reporte funcionan con datos temporales.
4. Restaurar/eliminar los datos temporales y verificar backups en R2.
5. Registrar fecha, resultado y responsable.

No promover la réplica durante esta prueba.

## 10. Failover (solo con autorización)

1. **Congelar escrituras** en el primario: detener el API principal o poner la app en modo solo lectura.
2. Verificar que la réplica alcanzó el LSN del primario:
   ```sql
   SELECT pg_last_wal_receive_lsn(), pg_last_wal_replay_lsn();
   ```
3. Promover la réplica:
   ```bash
   sudo pg_ctlcluster 17 main promote
   ```
4. Confirmar `pg_is_in_recovery() = false` en el nuevo primario.
5. Reconstruir el frontend Pages con `VITE_API_BASE_URL` apuntando al Worker standby.
6. Validar `/health`, login OIDC, cotización CU→RU, contabilidad y flujo QR/reporte.
7. Dejar el antiguo primario **apagado** hasta reconstruirlo como nueva réplica. Nunca permitir dos primarios escribibles.

## 11. Vuelta al primario

1. Detener escrituras en el standby promovido.
2. Reparar/reconstruir el antiguo primario como réplica del nuevo primario.
3. Verificar replicación.
4. Volver a publicar el frontend con la URL del API principal.
5. Solo entonces reanudar escrituras en UpCloud.

## 12. Limitaciones conocidas

- No hay dominio propio: URLs `*.workers.dev` y `*.pages.dev`; failover manual.
- Cloudflare Containers no ofrece disco persistente; no poner PostgreSQL ni estado crítico dentro.
- R2/FUSE no tiene semántica POSIX completa ni rendimiento de SSD local: adecuado para KYC/archivos, no para la base.
- Cold start del Container: puede tardar segundos en arrancar tras inactividad.
- Workers/Pages son públicos: la protección real es OIDC y CORS, no la oscuridad de la URL.
