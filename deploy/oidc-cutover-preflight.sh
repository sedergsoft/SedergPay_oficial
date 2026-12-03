#!/usr/bin/env bash
# Preflight de SOLO LECTURA para el corte a SEDERG_AUTH_MODE=production.
# No modifica .env, contenedores ni base de datos.
#
# Uso (en el servidor, dentro de ~/sederg-pay):
#   bash deploy/oidc-cutover-preflight.sh
#
# Salida: lista de comprobaciones con [OK]/[WARN]/[FAIL] y código de salida 1
# si algún requisito obligatorio no se cumple. Ver docs/runbooks/oidc-cutover.md.

set -uo pipefail
cd "$(dirname "$0")/.." || exit 1

fail=0
ok()   { printf '  [OK]   %s\n' "$1"; }
warn() { printf '  [WARN] %s\n' "$1"; }
bad()  { printf '  [FAIL] %s\n' "$1"; fail=1; }

env_get() { grep -E "^$1=" .env 2>/dev/null | tail -1 | cut -d= -f2-; }

COMPOSE=(docker compose -f docker-compose.yml -f docker-compose.production.yml)

psql_scalar() {
  "${COMPOSE[@]}" exec -T postgres sh -c \
    "psql -U \"\$POSTGRES_USER\" -d \"\$POSTGRES_DB\" -tAc \"$1\"" 2>/dev/null | tr -d '[:space:]'
}

echo "== Preflight OIDC (solo lectura) =="
if [ ! -f .env ]; then
  echo "No existe .env en $(pwd); abortando." >&2
  exit 1
fi

echo
echo "1) Configuración OIDC"
issuer=$(env_get SEDERG_OIDC_ISSUER)
audience=$(env_get SEDERG_OIDC_AUDIENCE)
pubkey=$(env_get SEDERG_OIDC_PUBLIC_KEY)
jwks=$(env_get SEDERG_OIDC_JWKS_URI)

if [ -z "$issuer" ]; then
  bad "SEDERG_OIDC_ISSUER vacío"
elif printf '%s' "$issuer" | grep -qi 'example\.invalid'; then
  bad "SEDERG_OIDC_ISSUER es un placeholder: $issuer"
else
  ok "SEDERG_OIDC_ISSUER=$issuer"
fi

if [ -n "$audience" ]; then
  ok "SEDERG_OIDC_AUDIENCE=$audience"
else
  bad "SEDERG_OIDC_AUDIENCE vacío"
fi

if [ -n "$jwks" ]; then
  ok "SEDERG_OIDC_JWKS_URI configurado"
elif [ -n "$pubkey" ]; then
  ok "SEDERG_OIDC_PUBLIC_KEY configurado (sin JWKS; sin rotación automática)"
else
  bad "Falta SEDERG_OIDC_JWKS_URI o SEDERG_OIDC_PUBLIC_KEY"
fi
warn "Confirmar el algoritmo publicado por el IdP: el verificador permite RS256/ES384 (Logto actual: ES384)"

echo
echo "2) Mapeo de identidades (users.oidc_subject)"
total=$(psql_scalar "SELECT count(*) FROM users WHERE deleted_at IS NULL")
mapped=$(psql_scalar "SELECT count(*) FROM users WHERE deleted_at IS NULL AND oidc_subject IS NOT NULL")
admin_mapped=$(psql_scalar "SELECT count(*) FROM users WHERE role='admin' AND deleted_at IS NULL AND oidc_subject IS NOT NULL")

if [ -z "$total" ]; then
  warn "No se pudo consultar la base de datos; revisa que postgres esté arriba"
else
  echo "  usuarios activos: $total · mapeados: ${mapped:-0} · admins mapeados: ${admin_mapped:-0}"
  if [ "${mapped:-0}" -gt 0 ] 2>/dev/null; then
    ok "Hay usuarios con oidc_subject"
  else
    bad "Ningún usuario tiene oidc_subject: el login fallará tras el corte"
  fi
  if [ "${admin_mapped:-0}" -gt 0 ] 2>/dev/null; then
    ok "Hay al menos un admin con oidc_subject"
  else
    bad "Ningún admin tiene oidc_subject: perderías el acceso administrativo"
  fi
fi

echo
echo "3) Frontend"
frontend_mode=$(env_get VITE_AUTH_MODE)
case "$frontend_mode" in
  production|oidc) ok "VITE_AUTH_MODE=$frontend_mode" ;;
  hybrid) warn "VITE_AUTH_MODE=hybrid: modo de transición; el corte final aun no esta completo" ;;
  '') warn "VITE_AUTH_MODE sin definir (el compose usa 'development')" ;;
  *)  bad "VITE_AUTH_MODE=$frontend_mode; el build de producción debe usar 'production'" ;;
esac

echo
echo "4) Estado actual"
echo "  SEDERG_AUTH_MODE=$(env_get SEDERG_AUTH_MODE) (el corte lo cambia a 'production')"
echo "  SEDERG_ALLOW_DEV_HEADER_AUTH=$(env_get SEDERG_ALLOW_DEV_HEADER_AUTH) (el corte lo cambia a '0')"
proxies=$(env_get SEDERG_TRUSTED_PROXIES)
if [ -n "$proxies" ]; then
  ok "SEDERG_TRUSTED_PROXIES configurado"
else
  warn "SEDERG_TRUSTED_PROXIES vacio: IP de cliente detras de Caddy no sera confiable para rate limits/webhooks"
fi
redis_host=$(env_get SEDERG_REDIS_HOST)
if [ -n "$redis_host" ]; then
  ok "SEDERG_REDIS_HOST configurado (rate limit distribuido)"
else
  warn "SEDERG_REDIS_HOST vacio: rate limiter usa FileCache no compartido entre replicas"
fi

echo
if [ "$fail" -ne 0 ]; then
  echo "RESULTADO: NO listo para el corte. Corrige los [FAIL] antes de continuar."
  exit 1
fi

echo "RESULTADO: listo para el corte. Sigue docs/runbooks/oidc-cutover.md (backup, ventana y rollback)."
