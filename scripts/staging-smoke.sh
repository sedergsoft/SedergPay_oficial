#!/usr/bin/env bash
# Smoke de solo lectura para validar la capa pública de una API SEDERG_PAY.
# No inicia sesión, no envía mutaciones y no imprime tokens ni secretos.
#
# Uso:
#   API_BASE=https://api.example.test \
#   FRONTEND_ORIGIN=https://app.example.test \
#   ISSUER=https://tenant.example/oidc \
#   bash scripts/staging-smoke.sh
set -uo pipefail

API_BASE="${API_BASE:-}"
FRONTEND_ORIGIN="${FRONTEND_ORIGIN:-}"
ISSUER="${ISSUER:-}"
PASS=0
FAIL=0

pass() { printf '  [PASS] %s\n' "$1"; PASS=$((PASS + 1)); }
bad()  { printf '  [FAIL] %s\n' "$1"; FAIL=$((FAIL + 1)); }

if [ -z "$API_BASE" ]; then
  echo "API_BASE es obligatorio" >&2
  exit 2
fi
API_BASE="${API_BASE%/}"

jar=$(mktemp 2>/dev/null || printf '%s/staging-smoke-cookies.%s' "${TMPDIR:-/tmp}" "$$")
csrf_headers=""
trap 'rm -f "$jar" "$csrf_headers"' EXIT

echo "== Smoke SEDERG_PAY: $API_BASE =="

code=$(curl -sS -m 20 -o /dev/null -w '%{http_code}' "$API_BASE/health" || true)
[ "$code" = "200" ] && pass "health (HTTP 200)" || bad "health (HTTP $code)"

csrf_headers=$(mktemp 2>/dev/null || printf '%s/staging-smoke-csrf.%s' "${TMPDIR:-/tmp}" "$$")
csrf_origin_args=()
if [ -n "$FRONTEND_ORIGIN" ]; then
  csrf_origin_args=(-H "Origin: $FRONTEND_ORIGIN")
fi
body=$(curl -sS -m 20 -c "$jar" -b "$jar" -D "$csrf_headers" -w '\nHTTP:%{http_code}' \
  -H 'Accept: application/json' "${csrf_origin_args[@]}" "$API_BASE/api/v1/auth/csrf" || true)
csrf_code=$(printf '%s' "$body" | sed -n 's/.*HTTP:\([0-9]*\)$/\1/p')
csrf=$(printf '%s' "$body" | sed -n 's/.*"csrf_token"[[:space:]]*:[[:space:]]*"\([a-fA-F0-9]\{64\}\)".*/\1/p' | head -1)
if [ "$csrf_code" = "200" ] && [ -n "$csrf" ]; then
  pass "GET /auth/csrf (HTTP 200, token de 64 hex)"
else
  bad "GET /auth/csrf (HTTP ${csrf_code:-sin respuesta}, token invalido)"
fi
setcookie=$(grep -i '^set-cookie:.*sederg_csrf=' "$csrf_headers" | tail -1 | tr -d '\r')
rm -f "$csrf_headers"
if [ -n "$setcookie" ]; then
  if printf '%s' "$API_BASE" | grep -q '^https://'; then
    if printf '%s' "$setcookie" | grep -qi 'samesite=none' && printf '%s' "$setcookie" | grep -qi 'secure'; then
      pass "CSRF cookie tiene SameSite=None; Secure (HTTPS)"
    else
      bad "CSRF cookie en HTTPS sin SameSite=None; Secure"
    fi
  else
    pass "CSRF cookie presente (validacion SameSite=None; Secure solo aplica en HTTPS)"
  fi
else
  bad "CSRF cookie no presente en la respuesta /auth/csrf"
fi

if [ -n "$FRONTEND_ORIGIN" ]; then
  preflight=$(curl -sS -m 20 -D - -o /dev/null -X OPTIONS \
    -H "Origin: $FRONTEND_ORIGIN" \
    -H 'Access-Control-Request-Method: POST' \
    -H 'Access-Control-Request-Headers: content-type,x-csrf-token' \
    "$API_BASE/api/v1/profile" || true)
  allow_origin=$(printf '%s' "$preflight" | grep -i '^access-control-allow-origin:' | tail -1 | tr -d '\r')
  credentials=$(printf '%s' "$preflight" | grep -i '^access-control-allow-credentials:' | tail -1 | tr -d '\r')
  case "$allow_origin" in
    *"$FRONTEND_ORIGIN"*) pass "CORS preflight refleja el origen permitido" ;;
    *) bad "CORS preflight no refleja $FRONTEND_ORIGIN" ;;
  esac
  case "$credentials" in
    *true*) pass "CORS preflight permite credenciales" ;;
    *) bad "CORS preflight sin Access-Control-Allow-Credentials: true" ;;
  esac
fi

if [ -n "$ISSUER" ]; then
  discovery=$(curl -sS -m 20 "${ISSUER%/}/.well-known/openid-configuration" || true)
  if printf '%s' "$discovery" | grep -q 'ES384'; then
    pass "OIDC discovery anuncia ES384"
  else
    bad "OIDC discovery no anuncia ES384 (revisar algoritmo del tenant)"
  fi
fi

start=$(curl -sS -m 20 -D - -o /dev/null -w '\nHTTP_CODE:%{http_code}' \
  "$API_BASE/api/v1/auth/oidc/start" || true)
location=$(printf '%s' "$start" | grep -i '^location:' | tail -1 | tr -d '\r')
start_code=$(printf '%s' "$start" | sed -n 's/.*HTTP_CODE:\([0-9]\{3\}\)$/\1/p' | tail -1)
if [ "$start_code" = "302" ] && printf '%s' "$location" | grep -q 'code_challenge_method=S256'; then
  pass "OIDC start -> 302 con PKCE S256"
else
  bad "OIDC start (HTTP ${start_code:-sin respuesta}; location=${location:-ausente})"
fi

dev_code=$(curl -sS -m 20 -o /dev/null -w '%{http_code}' \
  -H 'X-User-Public-Id: 00000000-0000-4000-8000-000000000000' \
  "$API_BASE/api/v1/auth/me" || true)
case "$dev_code" in
  401|403) pass "X-User-Public-Id rechazado en modo publico (HTTP $dev_code)" ;;
  *) bad "X-User-Public-Id no fue rechazado (HTTP $dev_code)" ;;
esac

echo
echo "RESULTADO: $PASS PASS / $FAIL FAIL"
[ "$FAIL" -eq 0 ]
