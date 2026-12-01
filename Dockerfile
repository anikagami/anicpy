# syntax=docker/dockerfile:1.7

ARG PHP_VERSION=8.4
ARG NODE_VERSION=22
ARG S6_OVERLAY_VERSION=3.2.3.2


# pcntl lets the queue worker and the scheduler stop between jobs when asked to, and lets the worker enforce a job's timeout.
FROM dunglas/frankenphp:1-php${PHP_VERSION}-bookworm AS php-base

RUN apt-get update \
    && apt-get install -y --no-install-recommends libicu-dev \
    && docker-php-ext-install -j"$(nproc)" intl pcntl \
    && rm -rf /var/lib/apt/lists/*


FROM php-base AS php-dependencies

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app

COPY composer.json composer.lock ./
RUN --mount=type=cache,target=/tmp/composer-cache COMPOSER_CACHE_DIR=/tmp/composer-cache composer install \
    --no-dev \
    --no-interaction \
    --no-progress \
    --no-autoloader \
    --no-scripts \
    --prefer-dist

COPY . .
RUN mkdir -p bootstrap/cache storage/framework/views \
    && composer dump-autoload --no-dev --optimize --no-interaction


FROM --platform=$BUILDPLATFORM node:${NODE_VERSION}-bookworm-slim AS frontend

WORKDIR /app

COPY package.json package-lock.json ./
RUN --mount=type=cache,target=/root/.npm npm ci --no-audit --no-fund

COPY . .
COPY --from=php-dependencies /app/vendor ./vendor
RUN npm run build


# The process supervisor that runs the web server, the scheduler and the queue worker in the one container. The release
# is pinned, and each archive is checked against the checksum published with that release.
FROM debian:bookworm-slim AS s6-overlay

ARG S6_OVERLAY_VERSION
ARG TARGETARCH

RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates curl xz-utils \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /tmp/s6

RUN set -eu; \
    case "$TARGETARCH" in \
        amd64) arch=x86_64; arch_sha256=e6befcc96a437a3831386ecfc51808c5d3e939dc5fe3c02ae9284599e8aa2408 ;; \
        arm64) arch=aarch64; arch_sha256=b17f17a82e7a515c682a91edaf2ffdabb73f891981b6c1fd712115693a2f8b4c ;; \
        *) echo "s6-overlay has no checksum for the architecture '$TARGETARCH'." >&2; exit 1 ;; \
    esac; \
    noarch_sha256=5379750ed30a84bbd2e2dd74847ba6b5bd29cd0b2e3ea2ec58049b57eb2eda12; \
    release="https://github.com/just-containers/s6-overlay/releases/download/v${S6_OVERLAY_VERSION}"; \
    curl -fsSLO "$release/s6-overlay-noarch.tar.xz"; \
    curl -fsSLO "$release/s6-overlay-$arch.tar.xz"; \
    printf '%s  %s\n' "$noarch_sha256" s6-overlay-noarch.tar.xz "$arch_sha256" "s6-overlay-$arch.tar.xz" | sha256sum -c -; \
    mkdir /s6-overlay; \
    tar -C /s6-overlay -Jxpf s6-overlay-noarch.tar.xz; \
    tar -C /s6-overlay -Jxpf "s6-overlay-$arch.tar.xz"


FROM debian:bookworm-slim AS app

LABEL org.opencontainers.image.source="https://github.com/anikagami/anicpy"
LABEL org.opencontainers.image.title="anicpy"
LABEL org.opencontainers.image.description="Self-hosted anime and manga list backups"

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        libargon2-1 \
        libcurl4 \
        libicu72 \
        libonig5 \
        libreadline8 \
        libsodium23 \
        libsqlite3-0 \
        libssl3 \
        libxml2 \
        zlib1g \
    && rm -rf /var/lib/apt/lists/*

COPY --from=s6-overlay /s6-overlay/ /

COPY --from=php-base /usr/local/bin/php /usr/local/bin/php
COPY --from=php-base /usr/local/etc/php /usr/local/etc/php
COPY --from=php-base /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=php-base /usr/local/bin/frankenphp /usr/local/bin/frankenphp
COPY --from=php-base /usr/local/lib/libphp.so /usr/local/lib/libwatcher-c.so.0 /usr/local/lib/libbrotli*.so.1 /usr/local/lib/

# PHP has no php.ini here, and its default memory limit of 128 MB is too tight for the largest lists. The queue worker
# is restarted well before this (see docker/s6-overlay/s6-rc.d/worker/run), so the limit only has to cover a single backup.
RUN printf 'memory_limit=256M\n' > /usr/local/etc/php/conf.d/zz-anicpy.ini

RUN ldconfig \
    && frankenphp version \
    && php --version \
    && php -r 'exit(extension_loaded("intl") && extension_loaded("pcntl") && extension_loaded("pdo_sqlite") && extension_loaded("sodium") && extension_loaded("zlib") && extension_loaded("mbstring") ? 0 : 1);' \
    && ! ldd /usr/local/bin/php /usr/local/lib/php/extensions/*/*.so | grep "not found"

COPY docker/s6-overlay/ /etc/s6-overlay/

WORKDIR /app

COPY . .
COPY --from=php-dependencies /app/vendor ./vendor
COPY --from=php-dependencies /app/bootstrap/cache/packages.php ./bootstrap/cache/packages.php
COPY --from=frontend /app/public/build ./public/build

RUN rm -f public/hot public/fonts-manifest.dev.json \
    && chmod +x \
        docker/config.sh \
        docker/ready.sh \
        /etc/s6-overlay/s6-rc.d/web/run \
        /etc/s6-overlay/s6-rc.d/scheduler/run \
        /etc/s6-overlay/s6-rc.d/worker/run \
    && mkdir -p \
        bootstrap/cache \
        storage/app/private \
        storage/app/public \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/lists \
        storage/logs \
    && install -d -o www-data -g www-data /var/lib/caddy \
    && chown -R www-data:www-data bootstrap/cache storage

# The SQLite database, the application key and the logs all live in storage, so this is the one volume to keep.
ENV XDG_DATA_HOME=/var/lib/caddy \
    APP_ENV=production \
    APP_DEBUG=false \
    DB_CONNECTION=sqlite \
    DB_DATABASE=/app/storage/database.sqlite \
    LOG_CHANNEL=stack \
    LOG_STACK=daily \
    LOG_DAILY_DAYS=14

# A failed set-up step (storage, key or migrations) stops the container instead of leaving it half started. On a stop,
# the services get 8 of the 10 seconds Docker allows, so a backup that is running can finish. One that takes longer is
# interrupted, and backup:recover cleans up after it.
#
# s6 itself reports only warnings and errors, not every service it starts; the start-up lines come from docker/config.sh
# and docker/ready.sh.
#
# /command holds with-contenv, which gives a command run with `docker exec` the container's environment, including the
# application key that was generated at start-up:
#   docker exec -u www-data anicpy with-contenv php artisan admin:provision
ENV S6_VERBOSITY=1 \
    S6_BEHAVIOUR_IF_STAGE2_FAILS=2 \
    S6_SERVICES_GRACETIME=8000 \
    S6_KILL_GRACETIME=1000 \
    PATH="/command:${PATH}"

VOLUME ["/app/storage"]

EXPOSE 8000

HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 \
    CMD curl -fsS http://127.0.0.1:8000/up >/dev/null || exit 1

ENTRYPOINT ["/init"]
