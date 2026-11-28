FROM php:8.3-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libzip-dev unzip libpq-dev curl ca-certificates fuse util-linux clamav clamav-daemon \
    && docker-php-ext-configure zip \
    && docker-php-ext-install bcmath pdo_pgsql zip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

ARG TIGRISFS_VERSION=1.2.1
RUN ARCH=$(uname -m) \
    && case "$ARCH" in x86_64) ARCH=amd64 ;; aarch64) ARCH=arm64 ;; esac \
    && curl -fL "https://github.com/tigrisdata/tigrisfs/releases/download/v${TIGRISFS_VERSION}/tigrisfs_${TIGRISFS_VERSION}_linux_${ARCH}.tar.gz" -o /tmp/tigrisfs.tar.gz \
    && tar -xzf /tmp/tigrisfs.tar.gz -C /usr/local/bin/ \
    && rm -f /tmp/tigrisfs.tar.gz \
    && chmod +x /usr/local/bin/tigrisfs

WORKDIR /app
COPY backend/composer.json backend/composer.lock ./
RUN composer install --no-interaction --no-progress --prefer-dist
COPY backend/ .
COPY backend/docker/php/app.ini /usr/local/etc/php/conf.d/zz-sederg.ini
COPY cloudflare/standby/container/clamd.conf /etc/clamav/clamd.conf
COPY cloudflare/standby/container/entrypoint.sh /usr/local/bin/entrypoint.sh

RUN chmod +x /usr/local/bin/entrypoint.sh \
    && mkdir -p /var/lib/sederg-private runtime/logs runtime/debug runtime/cache \
        /var/lib/clamav /var/log/clamav /var/run/clamav

EXPOSE 8080
CMD ["/usr/local/bin/entrypoint.sh"]
