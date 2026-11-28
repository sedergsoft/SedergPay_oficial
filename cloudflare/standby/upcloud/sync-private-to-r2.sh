#!/usr/bin/env bash
# =============================================================================
# SEDERG_PAY — sincronizar archivos privados/KYC con R2
#
#   PRIVATE_DIR=/ruta/al/volumen/private bash ... sync-private-to-r2.sh push
#   PRIVATE_DIR=/ruta/al/volumen/private bash ... sync-private-to-r2.sh pull
#
# No usa --delete: una sincronización parcial no debe borrar archivos remotos.
# Requiere AWS CLI v2 y credenciales R2 en el entorno.
# =============================================================================
set -euo pipefail

direction="${1:?Uso: sync-private-to-r2.sh push|pull}"
: "${PRIVATE_DIR:?PRIVATE_DIR es obligatorio}"
: "${R2_ACCOUNT_ID:?R2_ACCOUNT_ID es obligatorio}"
: "${R2_BUCKET_NAME:?R2_BUCKET_NAME es obligatorio}"
: "${AWS_ACCESS_KEY_ID:?AWS_ACCESS_KEY_ID es obligatorio}"
: "${AWS_SECRET_ACCESS_KEY:?AWS_SECRET_ACCESS_KEY es obligatorio}"

if [[ "$direction" != "push" && "$direction" != "pull" ]]; then
  echo "Dirección inválida: $direction (usa push o pull)" >&2
  exit 2
fi

endpoint="https://${R2_ACCOUNT_ID}.r2.cloudflarestorage.com"
remote="s3://${R2_BUCKET_NAME}/private/standby/"

case "$direction" in
  push)
    aws s3 sync "$PRIVATE_DIR/" "$remote" --endpoint-url "$endpoint"
    ;;
  pull)
    mkdir -p "$PRIVATE_DIR"
    aws s3 sync "$remote" "$PRIVATE_DIR/" --endpoint-url "$endpoint"
    ;;
esac

echo "OK: sincronización $direction completada"
