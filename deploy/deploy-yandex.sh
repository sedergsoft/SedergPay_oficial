#!/usr/bin/env bash
# =============================================================================
# SEDERG_PAY — despliegue en el servidor Yandex Cloud (manual o desde GitHub Actions)
#
#   bash deploy/deploy-yandex.sh [--full-rebuild=true|false] [--skip-migrations=true|false]
#
# Es idempotente y devuelve código de salida distinto de 0 si algo falla
# (para que GitHub Actions marque el job en rojo). Si el backend nuevo no
# pasa la comprobación de salud, se restaura automáticamente la imagen
# anterior.
#
# Requisitos: .env presente en el directorio de trabajo y con permisos 600.
# =============================================================================
set -euo pipefail

COMPOSE=(docker compose -f docker-compose.yml -f docker-compose.production.yml -f docker-compose.logto.yml)
FULL_REBUILD=false
SKIP_MIGRATIONS=false
PROJECT="$(basename "$(pwd)")"
BACKEND_IMAGE="${DEPLOY_BACKEND_IMAGE:-${PROJECT}-backend}"
HEALTH_RETRIES="${DEPLOY_HEALTH_RETRIES:-40}"
HEALTH_INTERVAL="${DEPLOY_HEALTH_INTERVAL:-5}"

while [[ $# -gt 0 ]]; do
  case "$1" in
    --full-rebuild=*)  FULL_REBUILD="${1#*=}" ;;
    --skip-migrations=*) SKIP_MIGRATIONS="${1#*=}" ;;
    -h|--help) sed -n '2,14p' "$0"; exit 0 ;;
    *) echo "Opción desconocida: $1" >&2; exit 2 ;;
  esac
  shift
done

log()  { printf '\n\033[1;36m==> %s\033[0m\n' "$*"; }
warn() { printf '\033[1;33m[aviso] %s\033[0m\n' "$*"; }

if [[ ! -f .env ]]; then
  echo "Falta .env. Copia deploy/yandex.env.example a .env y complétalo (o usa el secret YANDEX_DEPLOY_ENV del workflow)." >&2
  exit 1
fi
chmod 600 .env

log "Validando variables obligatorias"
required=(API_DOMAIN TLS_EMAIL SEDERG_DB_PASSWORD SEDERG_COOKIE_KEY SEDERG_PII_KEY SEDERG_ACCOUNT_ENCRYPTION_KEY)
missing=()
for key in "${required[@]}"; do
  grep -Eq "^${key}=.+" .env || missing+=("${key}")
done
if (( ${#missing[@]} > 0 )); then
  printf 'Variables vacías o ausentes en .env: %s\n' "${missing[*]}" >&2
  exit 1
fi

# Si se va a operar con dinero real, exigir la configuración completa antes de
# desplegar. En sandbox no se exige nada adicional.
if grep -Eq '^YOOKASSA_ENVIRONMENT=production' .env; then
  log "Validando configuración de YooKassa producción"
  yk_missing=()
  for key in YOOKASSA_SHOP_ID YOOKASSA_SECRET_KEY YOOKASSA_RETURN_URL SEDERG_TRUSTED_PROXIES; do
    grep -Eq "^${key}=.+" .env || yk_missing+=("${key}")
  done
  if (( ${#yk_missing[@]} > 0 )); then
    printf 'Faltan variables obligatorias para YooKassa producción: %s\n' "${yk_missing[*]}" >&2
    exit 1
  fi
  # Una clave test_ no mueve dinero real. Si se va a operar anunciando
  # producción, exigir el escape explícito o una clave live.
  if grep -Eq '^YOOKASSA_SECRET_KEY=test_' .env \
    && ! grep -Eqi '^YOOKASSA_ALLOW_TEST_KEYS=(1|true|yes|on)' .env; then
    echo "YOOKASSA_SECRET_KEY es una clave test_ con YOOKASSA_ENVIRONMENT=production." >&2
    echo "Usa la clave real o define YOOKASSA_ALLOW_TEST_KEYS=1 para una fase de prueba controlada." >&2
    exit 1
  fi
  # El bypass del webhook solo existe si además se desactiva explícitamente la
  # allowlist. Con IP check enforzado, development no habilita cobros falsos.
  if grep -Eq '^SEDERG_AUTH_MODE=development' .env && ! grep -Eq '^YOOKASSA_WEBHOOK_IP_CHECK=enforce' .env; then
    echo "Con YOOKASSA_ENVIRONMENT=production, YOOKASSA_WEBHOOK_IP_CHECK debe ser enforce" >&2
    exit 1
  fi
fi

install_reconciliation_cron() {
  local cron_file="backend/deploy/sederg-payments.cron"
  if ! command -v crontab >/dev/null 2>&1 || [[ ! -f "$cron_file" ]]; then
    warn "No se pudo instalar automáticamente el cron; instala $cron_file manualmente."
    return 0
  fi
  if crontab -l 2>/dev/null | grep -q 'payments/sync-yookassa'; then
    return 0
  fi
  sed "s#/home/deploy/sederg-pay#${PWD}#g" "$cron_file" | crontab -
  log "Cron de conciliación YooKassa instalado (cada 5 minutos)"
}

domain="$(grep -E '^API_DOMAIN=' .env | cut -d= -f2- | tr -d '"\r')"

log "Actualizando imágenes base (postgres, clamav, caddy)"
"${COMPOSE[@]}" pull postgres clamav caddy || warn "No se pudieron actualizar todas las imágenes base; se sigue con las locales."

log "Guardando la imagen actual para poder revertir"
if docker image inspect "${BACKEND_IMAGE}:latest" >/dev/null 2>&1; then
  docker tag "${BACKEND_IMAGE}:latest" "${BACKEND_IMAGE}:rollback"
  echo "Imagen de rollback: ${BACKEND_IMAGE}:rollback"
else
  warn "No hay imagen previa: este despliegue no podrá revertirse automáticamente."
fi

rollback() {
  echo "" >&2
  echo "=== DESPLIEGUE FALLIDO: revirtiendo a la imagen anterior ===" >&2
  if docker image inspect "${BACKEND_IMAGE}:rollback" >/dev/null 2>&1; then
    docker tag "${BACKEND_IMAGE}:rollback" "${BACKEND_IMAGE}:latest"
    "${COMPOSE[@]}" up -d --no-build --force-recreate backend caddy rate-updater >&2 || true
    sleep 10
    curl -fsS "https://${domain}/health" >&2 || true
    echo "" >&2
  else
    echo "No hay imagen de rollback disponible." >&2
  fi
  "${COMPOSE[@]}" ps >&2 || true
  "${COMPOSE[@]}" logs --tail=60 backend caddy >&2 || true
}
trap rollback ERR

log "Construyendo la imagen del backend"
if [[ "${FULL_REBUILD}" == "true" ]]; then
  "${COMPOSE[@]}" build --no-cache backend
else
  "${COMPOSE[@]}" build backend
fi

log "Levantando infraestructura (PostgreSQL + ClamAV)"
"${COMPOSE[@]}" up -d postgres clamav

if [[ "${SKIP_MIGRATIONS}" != "true" ]]; then
  log "Aplicando migraciones"
  MIGRATOR_USER="$(grep -E '^SEDERG_MIGRATOR_DB_USER=' .env | cut -d= -f2- | tr -d '"\r' || true)"
  MIGRATOR_PASS="$(grep -E '^SEDERG_MIGRATOR_DB_PASSWORD=' .env | cut -d= -f2- | tr -d '"\r' || true)"
  if [[ -n "${MIGRATOR_USER}" && -n "${MIGRATOR_PASS}" ]]; then
    "${COMPOSE[@]}" run --rm -e SEDERG_DB_USER="${MIGRATOR_USER}" -e SEDERG_DB_PASSWORD="${MIGRATOR_PASS}" backend php yii migrate --migrationPath=@app/migrations --interactive=0
  else
    warn "SEDERG_MIGRATOR_DB_USER/PASSWORD no configurados; ejecutando migraciones con el usuario de runtime."
    "${COMPOSE[@]}" run --rm backend php yii migrate --migrationPath=@app/migrations --interactive=0
  fi
else
  warn "Migraciones omitidas por parámetros del workflow."
fi

log "Arrancando API + frontend + Logto + Caddy + scheduler de tasas (con espera de salud)"
"${COMPOSE[@]}" up -d --build --wait --wait-timeout 300 backend frontend logto caddy rate-updater
# El Caddyfile se monta como archivo individual: rsync lo reemplaza por otro
# inodo y un contenedor ya creado sigue leyendo el anterior. Recrear caddy
# garantiza que se apliquen los cambios del Caddyfile en cada despliegue.
"${COMPOSE[@]}" up -d --force-recreate --wait caddy

log "Esperando /health en https://${domain}/health"
for i in $(seq 1 "${HEALTH_RETRIES}"); do
  if curl -fsS "https://${domain}/health" >/dev/null 2>&1; then
    trap - ERR
    install_reconciliation_cron
    echo "OK: https://${domain}/health"
    curl -fsS "https://${domain}/health"; echo
    "${COMPOSE[@]}" ps
    log "Despliegue completado correctamente"
    exit 0
  fi
  sleep "${HEALTH_INTERVAL}"
done

echo "No se pudo verificar https://${domain}/health tras $((HEALTH_RETRIES * HEALTH_INTERVAL)) s." >&2
exit 1
