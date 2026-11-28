#!/usr/bin/env bash
# Comprobación rápida del API standby desde el propio servidor.
set -euo pipefail

if [[ ! -f .env ]]; then
  echo "Falta .env" >&2
  exit 1
fi

domain="$(grep -E '^API_DOMAIN=' .env | cut -d= -f2- | tr -d '"' | tr -d "'")"
if [[ -z "$domain" ]]; then
  echo "API_DOMAIN vacío en .env" >&2
  exit 1
fi

echo "Comprobando https://${domain}/health"
curl -fsS "https://${domain}/health"
echo
