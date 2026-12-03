#!/bin/sh
set -eu

mkdir -p /app/runtime/logs /app/runtime/cache /app/runtime/debug /app/web/assets \
         /tmp/nginx-client-body /tmp/nginx-proxy /tmp/nginx-fastcgi /tmp/nginx-uwsgi /tmp/nginx-scgi

exec "$@"
