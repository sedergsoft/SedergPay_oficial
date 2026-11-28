#!/usr/bin/env bash
# =============================================================================
# SEDERG_PAY — desplegar el API standby en el segundo servidor UpCloud
#
#   cd ~/sederg-pay && bash cloudflare/standby/upcloud/deploy-standby.sh
#
# No aplica migraciones: PostgreSQL es una réplica física de solo lectura hasta
# que se promueve explícitamente. Tampoco arranca rate-updater ni el frontend.
# =============================================================================
set -euo pipefail

COMPOSE=(docker compose \
  -f docker-compose.yml \
  -f docker-compose.production.yml \
  -f cloudflare/standby/upcloud/docker-compose.standby.yml)

log()  { printf '\n\033[1;36m==> %s\033[0m\n' "$*"; }
warn() { printf '\033[1;33m[aviso] %s\033[0m\n' "$*"; }

if [[ ! -f .env ]]; then
  echo "Falta .env. Copia cloudflare/standby/upcloud/.env.example a .env y complétalo." >&2
  exit 1
fi
chmod 600 .env

log "Validando variables obligatorias del standby"
required=(API_DOMAIN TLS_EMAIL SEDERG_DB_PASSWORD SEDERG_COOKIE_KEY SEDERG_PII_KEY \
  SEDERG_ACCOUNT_ENCRYPTION_KEY SEDERG_STANDBY_TOKEN)
missing=()
for key in "${required[@]}"; do
  grep -Eq "^${key}=.+" .env || missing+=("${key}")
done
if (( ${#missing[@]} > 0 )); then
  printf 'Variables vacías o ausentes en .env: %s\n' "${missing[*]}" >&2
  exit 1
fi

domain="$(grep -E '^API_DOMAIN=' .env | cut -d= -f2- | tr -d '"' | tr -d "'")"

log "Preparando imágenes base"
"${COMPOSE[@]}" pull postgres clamav caddy || warn "No se pudieron actualizar todas las imágenes base."

log "Construyendo el backend"
"${COMPOSE[@]}" build backend

log "Levantando PostgreSQL y ClamAV"
"${COMPOSE[@]}" up -d postgres clamav

log "No se aplican migraciones (réplica de solo lectura)"
log "Arrancando API + Caddy"
"${COMPOSE[@]}" up -d --wait --wait-timeout 300 backend caddy

log "Verificando https://${domain}/health"
for i in $(seq 1 24); do
  if curl -fsS "https://${domain}/health" >/dev/null 2>&1; then
    echo "OK: https://${domain}/health"
    "${COMPOSE[@]}" ps
    exit 0
  fi
  sleep 5
done

echo "ERROR: /health no respondió en https://${domain}" >&2
"${COMPOSE[@]}" logs --tail=80 backend caddy >&2 || true
exit 1
