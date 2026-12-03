FROM php:8.3-fpm@sha256:f4156d29d5d5926242b563ae311a493b2718154d3030335564a3078638a9793c

RUN apt-get update \
    && apt-get install -y --no-install-recommends nginx qpdf libzip-dev unzip libpq-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev \
    && docker-php-ext-configure gd --with-jpeg --with-freetype \
    && docker-php-ext-configure zip \
    && docker-php-ext-install bcmath gd pdo_pgsql zip \
    && rm -rf /var/lib/apt/lists/* /etc/nginx/sites-enabled/default

# PHP limits and error handling (zz-sederg.ini loads last and wins on overlaps).
COPY docker/php-uploads.ini /usr/local/etc/php/conf.d/zz-sederg-uploads.ini
COPY docker/php/app.ini /usr/local/etc/php/conf.d/zz-sederg.ini
COPY docker/nginx.conf /etc/nginx/nginx.conf
RUN rm -f /usr/local/etc/php-fpm.d/www.conf
COPY docker/php-fpm-pool.conf /usr/local/etc/php-fpm.d/zzzz-sederg.conf
COPY docker/entrypoint.sh /usr/local/bin/sederg-entrypoint.sh
RUN chmod +x /usr/local/bin/sederg-entrypoint.sh

COPY --from=composer:2@sha256:5b2137f112f939a92788ceb5e55f54859d9dbf467a44037cf7760bdda949f365 /usr/bin/composer /usr/bin/composer
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-interaction --no-progress --prefer-dist
COPY . .

# runtime/, web/assets excluded by .dockerignore; Yii needs them at runtime.
RUN mkdir -p runtime/logs runtime/debug runtime/cache web/assets /var/lib/sederg-private \
             /tmp/nginx-client-body /tmp/nginx-proxy /tmp/nginx-fastcgi /tmp/nginx-uwsgi /tmp/nginx-scgi \
    && groupadd --system --gid 10001 appuser \
    && useradd --system --uid 10001 --gid appuser --home-dir /app --no-create-home appuser \
    && chown -R appuser:appuser /app /var/lib/sederg-private /tmp/nginx-client-body /tmp/nginx-proxy /tmp/nginx-fastcgi /tmp/nginx-uwsgi /tmp/nginx-scgi \
    && touch /tmp/nginx.pid && chown appuser:appuser /tmp/nginx.pid

# USER applied in docker-compose.production.yml; dev bind mount needs root or host UID mapping.
ENTRYPOINT ["/usr/local/bin/sederg-entrypoint.sh"]
CMD ["sh", "-c", "php-fpm -D && exec nginx -g 'daemon off;'"]
