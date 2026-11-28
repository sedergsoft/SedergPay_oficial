#!/usr/bin/env bash
# =============================================================================
# SEDERG_PAY — inicializar la réplica PostgreSQL en el servidor standby
#
#   PRIMARY_HOST=IP_DEL_PRIMARIO REPL_PASSWORD=SECRETO \
#     bash cloudflare/standby/upcloud/setup-replica.sh
#
# Ejecutar UNA vez (o cuando se quiera reconstruir la réplica). El primario debe
# tener wal_level=replica, max_wal_senders slots y una regla pg_hba.conf que
# permita replicación desde esta IP. NO promueve la réplica.
# =============================================================================
set -euo pipefail

: "${PRIMARY_HOST:?PRIMARY_HOST es obligatorio}"
: "${PRIMARY_PORT:=5432}"
: "${REPL_PASSWORD:?REPL_PASSWORD es obligatorio}"
REPL_USER="${REPL_USER:-sederg_repl}"
DB_USER="${SEDERG_DB_USER:-sederg_app}"

PROJECT="${COMPOSE_PROJECT_NAME:-$(basename "$PWD")}"
VOLUME="${PROJECT}_sederg_postgres_data"
COMPOSE=(docker compose \
  -f docker-compose.yml \
  -f docker-compose.production.yml \
  -f cloudflare/standby/upcloud/docker-compose.standby.yml)

log() { printf '\n\033[1;36m==> %s\033[0m\n' "$*"; }

log "Deteniendo el stack standby"
"${COMPOSE[@]}" down

log "Recreando el volumen PostgreSQL (${VOLUME})"
if docker volume inspect "$VOLUME" >/dev/null 2>&1; then
  docker volume rm "$VOLUME" >/dev/null
fi
docker volume create "$VOLUME" >/dev/null

log "Copiando la base con pg_basebackup desde ${PRIMARY_HOST}:${PRIMARY_PORT}"
docker run --rm \
  -v "${VOLUME}:/target" \
  postgres:17-alpine \
  sh -c '
    set -eu
    rm -rf /target/* /target/.[!.]* /target/..?* 2>/dev/null || true
    pg_basebackup \
      -d "host=${1} port=${2} user=${3} password=${4} application_name=sederg_standby" \
      -D /target -Fp -Xs -P -R
    chown -R 70:70 /target
  ' sh "$PRIMARY_HOST" "$PRIMARY_PORT" "$REPL_USER" "$REPL_PASSWORD"

log "Arrancando PostgreSQL en modo réplica"
"${COMPOSE[@]}" up -d postgres

log "Esperando a que pg_is_in_recovery() devuelva true"
for i in $(seq 1 30); do
  if "${COMPOSE[@]}" exec -T postgres \
      psql -U "$DB_USER" -d sederg_pay -tAc 'SELECT pg_is_in_recovery();' \
      | grep -qi true; then
    echo "OK: PostgreSQL está en modo réplica"
    "${COMPOSE[@]}" exec -T postgres \
      psql -U "$DB_USER" -d sederg_pay -tAc \
      'SELECT status, receive_start_lsn, latest_end_lsn FROM pg_stat_wal_receiver;'
    exit 0
  fi
  sleep 2
done

echo "ERROR: la réplica no alcanzó pg_is_in_recovery()=true" >&2
"${COMPOSE[@]}" logs --tail=60 postgres >&2 || true
exit 1
