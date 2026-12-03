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
RUN mkdir -p runtime/logs runtime/debug runtime/cache web/assets /var/lib/sederg-private \
    && groupadd --system --gid 10001 appuser \
    && useradd --system --uid 10001 --gid appuser --home-dir /app --no-create-home appuser \
    && chown -R appuser:appuser /app /var/lib/sederg-private
# USER se aplica en docker-compose.production.yml; en dev el bind mount de /app
# requiere root o mapeo de UID del host.
CMD ["sh","-c","php yii serve 0.0.0.0:${PORT:-8080} --docroot=web"]
