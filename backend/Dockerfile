FROM php:8.3-cli
RUN apt-get update \
    && apt-get install -y --no-install-recommends libzip-dev unzip libpq-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev \
    && docker-php-ext-configure gd --with-jpeg --with-freetype \
    && docker-php-ext-configure zip \
    && docker-php-ext-install bcmath gd pdo_pgsql zip \
    && rm -rf /var/lib/apt/lists/*
# KYC uploads allow up to 5 MB per document; PHP's 2 MB default rejects
# those files before the application can validate them.
COPY docker/php-uploads.ini /usr/local/etc/php/conf.d/zz-sederg-uploads.ini
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
# Limites de subida y de memoria: por defecto PHP rechaza cualquier fichero
# de mas de 2 MB y los avisos en pantalla rompen la respuesta JSON y el CORS.
COPY docker/php/app.ini /usr/local/etc/php/conf.d/zz-sederg.ini
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-interaction --no-progress --prefer-dist
COPY . .
# runtime/ y web/assets son excluidos por .dockerignore; Yii los necesita en
# tiempo de ejecucion (logs, cache, assets publicados) tambien fuera de Compose.
# Nota de hardening: ejecutar como usuario no-root requiere alinear permisos de volúmenes
# (runtime, web/assets, almacenamiento privado). Validar en staging antes de forzar USER.
RUN mkdir -p runtime/logs runtime/debug runtime/cache
CMD ["sh","-c","php yii serve 0.0.0.0:${PORT:-8080} --docroot=web"]
