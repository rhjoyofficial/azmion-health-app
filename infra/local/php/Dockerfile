# Server image for local work (D-21): PHP 8.5 on Linux, because Horizon needs pcntl + posix.
# Versions are pinned; change them only through a CR.
FROM php:8.5.13-cli-trixie

COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pcntl posix pdo_pgsql pgsql redis intl gd zip bcmath exif sodium opcache

COPY --from=composer:2.10.3 /usr/bin/composer /usr/local/bin/composer

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip postgresql-client \
    && rm -rf /var/lib/apt/lists/*

COPY php.ini /usr/local/etc/php/conf.d/zz-biohealth.ini

WORKDIR /var/www/server
