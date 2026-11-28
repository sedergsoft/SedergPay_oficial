#!/bin/sh
# =============================================================================
# SEDERG_PAY — entrypoint del API standby en Cloudflare Containers
#
# Monta R2 (S3 API) en /var/lib/sederg-private para archivos privados/KYC,
# arranca ClamAV embebido y después inicia Yii. La base de datos NO vive aquí:
# es una réplica PostgreSQL en otra región de UpCloud. El disco del Container
# es efímero.
# =============================================================================
set -eu

: "${R2_ACCOUNT_ID:?R2_ACCOUNT_ID es obligatorio}"
: "${R2_BUCKET_NAME:?R2_BUCKET_NAME es obligatorio}"
: "${AWS_ACCESS_KEY_ID:?AWS_ACCESS_KEY_ID es obligatorio}"
: "${AWS_SECRET_ACCESS_KEY:?AWS_SECRET_ACCESS_KEY es obligatorio}"

MOUNT_POINT=/var/lib/sederg-private
PORT="${PORT:-8080}"

mkdir -p "$MOUNT_POINT"

/usr/local/bin/tigrisfs \
  --endpoint "https://${R2_ACCOUNT_ID}.r2.cloudflarestorage.com" \
  --region auto \
  -f "$R2_BUCKET_NAME" \
  "$MOUNT_POINT" &
fuse_pid=$!

clamd_pid=""
app_pid=""
cleanup() {
  if [ -n "$app_pid" ]; then
    kill "$app_pid" 2>/dev/null || true
  fi
  if [ -n "$clamd_pid" ]; then
    kill "$clamd_pid" 2>/dev/null || true
  fi
  fusermount -u "$MOUNT_POINT" 2>/dev/null || true
  kill "$fuse_pid" 2>/dev/null || true
}
trap cleanup EXIT INT TERM

attempt=0
until mountpoint -q "$MOUNT_POINT"; do
  if ! kill -0 "$fuse_pid" 2>/dev/null; then
    echo "ERROR: tigrisfs salió antes de montar R2" >&2
    exit 1
  fi
  attempt=$((attempt + 1))
  if [ "$attempt" -ge 30 ]; then
    echo "ERROR: timeout montando R2 en $MOUNT_POINT" >&2
    exit 1
  fi
  sleep 1
done

mkdir -p "$MOUNT_POINT/private"

# El disco es efímero: si no hay firmas embebidas, descargarlas al arrancar.
if ! ls /var/lib/clamav/*.cvd >/dev/null 2>&1; then
  echo "Descargando firmas de ClamAV"
  freshclam --quiet
fi

echo "Iniciando ClamAV en 127.0.0.1:3310"
clamd --config-file=/etc/clamav/clamd.conf &
clamd_pid=$!

attempt=0
until clamdscan --ping=3 --host=127.0.0.1 --port=3310 >/dev/null 2>&1; do
  if ! kill -0 "$clamd_pid" 2>/dev/null; then
    echo "ERROR: clamd salió antes de estar listo" >&2
    exit 1
  fi
  attempt=$((attempt + 1))
  if [ "$attempt" -ge 30 ]; then
    echo "ERROR: timeout esperando ClamAV" >&2
    exit 1
  fi
  sleep 1
done

echo "R2 y ClamAV listos; iniciando Yii en puerto $PORT"
php yii serve "0.0.0.0:${PORT}" --docroot=web &
app_pid=$!
wait "$app_pid"
