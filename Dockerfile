# Multi-stage build (design.md, "Deployment and operations"):
#   php-base (runtime only) -> app (php-fpm, non-root) -> test (+ dev dependencies, tests/)
#   php-base -> build-tools (composer, unzip) -> vendor (no dev) -> vendor-dev (with dev)
#   vendor -> assets (Vite build) -> web (nginx-unprivileged, static files only)
#
# Every base image is pinned by its multi-arch index digest, so amd64 and arm64 hosts get the
# same release. To update one: docker buildx imagetools inspect <image>:<tag>, then copy the
# top-level "Digest" line here. There is deliberately no "# syntax=" line: it would pull an
# extra, unpinned frontend image; the BuildKit built into Docker Engine 23+ handles this file.
# Runtime configuration (APP_ENV, DB, cache, session, key file) lives in docker-compose.yml,
# never in this file: the test stage inherits every ENV from the app stage.
# The app image holds no compiler, no composer, no curl binary, no tests/ and no phpunit.xml.

# Base images are written literally in each FROM line (no ARG indirection), so checkov
# CKV_DOCKER_7 and the CI digest checks can read them. The node image is pinned on the
# "FROM node:...@sha256:... AS assets" line, nginx on "FROM ... AS web".

FROM composer:2.11.3@sha256:faffbcaa22e8687143d4d26d474105f78a9ab13cd2835e3292b52d2768d75e50 AS composer

# ---------------------------------------------------------------------------------------------
# php-base: runtime only. PHP 8.4 FPM + CLI with GD (JPEG, PNG, WebP), the "app" user and our
# ini/pool files. GD is compiled here, then the whole build toolchain is purged: the image's
# PHPIZE_DEPS (gcc, g++, make, autoconf, dpkg-dev, ...), the -dev packages, curl and xz-utils.
# Shared libraries are kept by asking ldd what every binary and extension under /usr/local
# needs (the docker-library apt-mark pattern), so PHP's own libcurl, libxml2, libsqlite3,
# libargon2 etc. and GD's libjpeg, libpng and libwebp stay. dpkg-query's usr-merge
# "diversion by ..." lines are dropped, and a path no package owns is tolerated (upstream runs
# this pipeline without pipefail).
# The assertions run after the purge, so they also prove the runtime libraries stayed: the
# build fails if GD lacks JPEG, PNG or WebP, if PHP lacks Argon2id or pdo_sqlite, or if a
# compiler, make or curl is still present.
# The "app" user's home is /tmp (a tmpfs in the app service), so tools such as tinker can keep
# their config there while the rest of the filesystem stays read-only.
# ---------------------------------------------------------------------------------------------
FROM php:8.4.28-fpm-trixie@sha256:89598ce2b089ebe8dd3772f7188a2d47300145fbcea6578de2db96c8e8f026bb AS php-base
ARG UID=1000
ARG GID=1000
SHELL ["/bin/bash", "-o", "pipefail", "-c"]
RUN set -eux; \
    savedAptMark="$(apt-mark showmanual | grep -vxE 'autoconf|dpkg-dev|file|g\+\+|gcc|libc6-dev|make|pkg-config|re2c|curl|xz-utils')"; \
    apt-get update; \
    apt-get install -y --no-install-recommends libjpeg62-turbo-dev libpng-dev libwebp-dev; \
    docker-php-ext-configure gd --with-jpeg --with-webp; \
    docker-php-ext-install -j"$(nproc)" gd; \
    apt-mark auto '.*' > /dev/null; \
    apt-mark manual $savedAptMark > /dev/null; \
    find /usr/local -type f \( -perm -u+x -o -name '*.so' \) -exec ldd '{}' ';' 2>/dev/null \
        | awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); printf "*%s\n", so }' \
        | sort -u \
        | { xargs -r dpkg-query --search 2>/dev/null || true; } \
        | grep -v '^diversion ' \
        | cut -d: -f1 \
        | sort -u \
        | xargs -r apt-mark manual; \
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false; \
    rm -rf /var/lib/apt/lists/* /usr/src/php.tar.xz; \
    php -r 'exit((imagetypes() & (IMG_JPG|IMG_PNG|IMG_WEBP)) === (IMG_JPG|IMG_PNG|IMG_WEBP) ? 0 : 1);' \
        || { echo 'GD must support JPEG, PNG and WebP' >&2; exit 1; }; \
    php -r 'exit(defined("PASSWORD_ARGON2ID") ? 0 : 1);' \
        || { echo 'PHP must be built with Argon2id (PASSWORD_ARGON2ID)' >&2; exit 1; }; \
    php -r 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);' \
        || { echo 'pdo_sqlite is missing' >&2; exit 1; }; \
    php-fpm -t; \
    for tool in gcc cc g++ make curl; do \
        if command -v "$tool" > /dev/null; then echo "build tool still present: $tool" >&2; exit 1; fi; \
    done; \
    groupadd --gid "$GID" app; \
    useradd --uid "$UID" --gid app --home-dir /tmp --no-create-home --no-log-init --shell /usr/sbin/nologin app

COPY docker/php/app.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/php/fpm-pool.conf /usr/local/etc/php-fpm.d/zz-app.conf
# OPcache must be loaded for FPM (checked after app.ini is in place).
RUN php -d opcache.enable_cli=1 -r 'exit(function_exists("opcache_get_status") ? 0 : 1);' \
        || { echo 'OPcache is not loaded' >&2; exit 1; }
WORKDIR /var/www/html

# ---------------------------------------------------------------------------------------------
# build-tools: composer and unzip, for the dependency stages only (never in the app image).
# ---------------------------------------------------------------------------------------------
FROM php-base AS build-tools
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends unzip; \
    rm -rf /var/lib/apt/lists/*
COPY --from=composer /usr/bin/composer /usr/bin/composer
ENV COMPOSER_HOME=/tmp/composer \
    COMPOSER_ALLOW_SUPERUSER=1

# ---------------------------------------------------------------------------------------------
# vendor: the application tree with production Composer dependencies and an optimised
# autoloader. tests/ and phpunit.xml are removed here, so the app image never contains them.
# ---------------------------------------------------------------------------------------------
FROM build-tools AS vendor
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader
COPY . .
RUN composer dump-autoload --optimize --no-dev --no-interaction \
 && composer check-platform-reqs --no-dev --no-interaction \
 && rm -rf tests phpunit.xml

# ---------------------------------------------------------------------------------------------
# vendor-dev: the same tree plus dev dependencies and tests/, for the test image only.
# ---------------------------------------------------------------------------------------------
FROM vendor AS vendor-dev
COPY tests ./tests
COPY phpunit.xml ./
RUN composer install --no-interaction --no-progress --prefer-dist

# ---------------------------------------------------------------------------------------------
# assets: Vite + Tailwind build. .npmrc (ignore-scripts=true, min-release-age) is copied BEFORE
# npm ci, so no package install script runs. Tailwind scans resources/ and vendor views.
# ---------------------------------------------------------------------------------------------
FROM node:24.23.0-trixie-slim@sha256:83079001d4ca6bf276035aa1c7b819b9542fc87a858a4fdc52ccc014bbf92143 AS assets
WORKDIR /app
COPY package.json package-lock.json .npmrc ./
RUN npm ci --no-fund
COPY --from=vendor /var/www/html ./
RUN npm run build \
 && find public \( -name '*.php' -o -name '.htaccess' \) -type f -delete \
 && test -f public/build/manifest.json \
 && test -z "$(find public -name '*.php')"

# ---------------------------------------------------------------------------------------------
# app: php-fpm runtime. Code is root-owned and read-only to "app"; only storage/ (the data
# volume) and bootstrap/cache are writable.
# ---------------------------------------------------------------------------------------------
FROM php-base AS app
COPY --from=vendor /var/www/html /var/www/html
COPY --from=assets /app/public/build /var/www/html/public/build
COPY --chmod=0755 docker/entrypoint.sh /usr/local/bin/app-entrypoint
# The official image leaves /var/www/html world-writable (1777); make the code tree root-owned
# and 0755 so the app user cannot add or change files outside storage/ and bootstrap/cache.
RUN set -eux; \
    if grep -q "$(printf '\r')" /usr/local/bin/app-entrypoint; then \
        echo 'docker/entrypoint.sh has CRLF line endings; check out with LF (see .gitattributes)' >&2; exit 1; \
    fi; \
    test ! -e tests; test ! -e phpunit.xml; \
    chown root:root /var/www/html; \
    chmod 0755 /var/www/html; \
    mkdir -p storage/app/private storage/database storage/framework/cache/data \
             storage/framework/sessions storage/framework/testing storage/framework/views storage/logs \
             bootstrap/cache; \
    chown -R app:app storage bootstrap/cache
USER app
HEALTHCHECK --interval=10s --timeout=3s --start-period=30s --retries=6 \
    CMD ["php", "-r", "exit(@fsockopen('127.0.0.1', 9000) ? 0 : 1);"]
ENTRYPOINT ["app-entrypoint"]
CMD ["php-fpm"]

# ---------------------------------------------------------------------------------------------
# test: the app image plus dev dependencies, tests/ and phpunit.xml, at the same paths
# (/var/www/html). Runs the suite; never serves traffic.
# ---------------------------------------------------------------------------------------------
FROM app AS test
COPY --from=composer /usr/bin/composer /usr/bin/composer
COPY --from=vendor-dev /var/www/html/vendor /var/www/html/vendor
COPY --from=vendor-dev --chown=app:app /var/www/html/bootstrap/cache /var/www/html/bootstrap/cache
COPY --from=vendor-dev /var/www/html/tests /var/www/html/tests
COPY --from=vendor-dev /var/www/html/phpunit.xml /var/www/html/phpunit.xml
HEALTHCHECK NONE
CMD ["php", "artisan", "test"]

# ---------------------------------------------------------------------------------------------
# web: nginx-unprivileged (runs as uid 101) with the static public/ tree only: no *.php, no
# storage. Every dynamic request goes to app:9000 with a fixed SCRIPT_FILENAME.
# ---------------------------------------------------------------------------------------------
FROM nginx/nginx-unprivileged:1.30.8-alpine@sha256:6d0c064fead7c19190cfaefb10a39281936be40cf2420da36596c74b4ebd82fd AS web
COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY docker/nginx/static-headers.conf /etc/nginx/snippets/static-headers.conf
COPY --from=assets /app/public /var/www/html/public
HEALTHCHECK --interval=10s --timeout=3s --start-period=10s --retries=6 \
    CMD ["wget", "-q", "-O", "/dev/null", "http://127.0.0.1:8080/up"]
