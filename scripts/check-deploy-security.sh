#!/usr/bin/env bash
set -euo pipefail

fail=0

echo "Checking public deployment configs for insecure development auth defaults..."

# deploy-pages.yml must not default to development auth for public deploys (preview-only is allowed)
if grep -n ': "${VITE_AUTH_MODE:=development}"' .github/workflows/deploy-pages.yml | grep -vq 'VITE_UI_PREVIEW\|preview'; then
  # if the match exists but not in a preview-guarded context on same line, check surrounding lines
  while IFS= read -r line; do
    ln=$(echo "$line" | cut -d: -f1)
    ctx=$(sed -n "$((ln-2)),$((ln+2))p" .github/workflows/deploy-pages.yml)
    if ! echo "$ctx" | grep -q 'VITE_UI_PREVIEW'; then
      echo "ERROR: deploy-pages.yml defaults VITE_AUTH_MODE to development outside preview guard (line $ln)"
      fail=1
    fi
  done < <(grep -n ': "${VITE_AUTH_MODE:=development}"' .github/workflows/deploy-pages.yml)
fi

# Public deployments must never enable the development identity header,
# including hybrid mode: it would allow public_id-as-identity authentication.
if grep -n "SEDERG_ALLOW_DEV_HEADER_AUTH=1" .github/workflows/*.yml deploy/upcloud.env.example deploy/yandex.env.example deploy/NORTHFLANK.md 2>/dev/null | grep -q .; then
  echo "ERROR: public deployment configuration contains SEDERG_ALLOW_DEV_HEADER_AUTH=1"
  fail=1
fi

# Northflank runbook must not recommend development auth mode
if grep -q '^SEDERG_AUTH_MODE=development' deploy/NORTHFLANK.md; then
  echo "ERROR: deploy/NORTHFLANK.md recommends SEDERG_AUTH_MODE=development"
  fail=1
fi

# Cloudflare Pages workflow must enforce production
if ! grep -q "VITE_AUTH_MODE" .github/workflows/deploy-cloudflare-pages.yml; then
  echo "ERROR: deploy-cloudflare-pages.yml missing VITE_AUTH_MODE guard"
  fail=1
fi
if grep -q "development" .github/workflows/deploy-cloudflare-pages.yml; then
  echo "ERROR: deploy-cloudflare-pages.yml contains development auth mode"
  fail=1
fi

# Public deploy env examples/docs should not set production deployments to development without warning
if grep -q '^VITE_AUTH_MODE=development' cloudflare/pages/README.md 2>/dev/null; then
  echo "ERROR: cloudflare/pages/README.md sets VITE_AUTH_MODE=development"
  fail=1
fi

# Production compose must not run backend as root
if ! grep -q 'user: "10001:10001"' docker-compose.production.yml; then
  echo "ERROR: docker-compose.production.yml must run backend services as non-root user 10001:10001"
  fail=1
fi

for env_file in deploy/upcloud.env.example deploy/yandex.env.example; do
  # Public deploy env examples should document trusted proxies, public deployment flags and Redis config
  if ! grep -q '^SEDERG_TRUSTED_PROXIES=' "$env_file" 2>/dev/null; then
    echo "ERROR: $env_file missing SEDERG_TRUSTED_PROXIES"
    fail=1
  fi
  if ! grep -q '^SEDERG_PUBLIC_DEPLOYMENT=' "$env_file" 2>/dev/null; then
    echo "ERROR: $env_file missing SEDERG_PUBLIC_DEPLOYMENT"
    fail=1
  fi
  if ! grep -q '^SEDERG_REDIS_HOST=' "$env_file" 2>/dev/null; then
    echo "ERROR: $env_file missing SEDERG_REDIS_HOST"
    fail=1
  fi
done

if [ "$fail" -ne 0 ]; then
  echo "Deploy security check failed."
  exit 1
fi

echo "Deploy security check passed."
