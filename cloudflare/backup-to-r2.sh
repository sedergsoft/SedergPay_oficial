#!/usr/bin/env bash
# =============================================================================
# SEDERG_PAY — copiar el último backup PostgreSQL (preferiblemente cifrado) a R2
#
#   R2_ACCOUNT_ID=... R2_BUCKET_NAME=sederg-pay-standby \
#   AWS_ACCESS_KEY_ID=... AWS_SECRET_ACCESS_KEY=... \
#   bash cloudflare/backup-to-r2.sh
#
# Requiere AWS CLI v2. Usa la API S3-compatible de R2. El bucket debe tener
# versionado/bloqueo de objetos según la política de retención.
# =============================================================================
set -euo pipefail

cd "$(dirname "$0")/.."

: "${R2_ACCOUNT_ID:?R2_ACCOUNT_ID es obligatorio}"
: "${R2_BUCKET_NAME:?R2_BUCKET_NAME es obligatorio}"
: "${AWS_ACCESS_KEY_ID:?AWS_ACCESS_KEY_ID es obligatorio}"
: "${AWS_SECRET_ACCESS_KEY:?AWS_SECRET_ACCESS_KEY es obligatorio}"

command -v aws >/dev/null 2>&1 || {
  echo "ERROR: se requiere AWS CLI v2 (aws s3 cp)" >&2
  exit 1
}

BACKUP_DIR="${BACKUP_DIR:-$HOME/backups}"
KEEP_DAYS="${KEEP_DAYS:-7}"
R2_PREFIX="${R2_PREFIX:-backups}"
ENDPOINT="https://${R2_ACCOUNT_ID}.r2.cloudflarestorage.com"

log() { printf '[r2-backup] %s\n' "$*"; }

log "Generando backup local"
bash deploy/backup-postgres-encrypted.sh --keep "$KEEP_DAYS"

artifact="$(find "$BACKUP_DIR" -maxdepth 1 -type f \
  \( -name 'sederg_*.dump.age' -o -name 'sederg_*.dump.gpg' -o -name 'sederg_*.dump' \) \
  -printf '%T@ %p\n' | sort -nr | head -1 | cut -d' ' -f2-)"

if [[ -z "$artifact" || ! -f "$artifact" ]]; then
  echo "ERROR: no se encontró un dump reciente en $BACKUP_DIR" >&2
  exit 1
fi

log "Artefacto: $artifact"
sha256sum "$artifact" > "${artifact}.sha256"

base="$(basename "$artifact")"
aws s3 cp "$artifact" \
  "s3://${R2_BUCKET_NAME}/${R2_PREFIX}/${base}" \
  --endpoint-url "$ENDPOINT"
aws s3 cp "${artifact}.sha256" \
  "s3://${R2_BUCKET_NAME}/${R2_PREFIX}/${base}.sha256" \
  --endpoint-url "$ENDPOINT"

log "OK: s3://${R2_BUCKET_NAME}/${R2_PREFIX}/${base}"
