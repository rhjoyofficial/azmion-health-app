# The app as it runs on a server (plan-WP-25 decision 26): the web server, every worker, the scheduler and the live line are this one image.
# No .env, no tests, no sample people, no developer packages inside; nobody in here is root.
# The versions are the ones the tests run with (infra/local/php). They carry no digest on purpose: the monthly `dc build --pull` brings the
# repairs of Debian under the same version. Another version only through a CR.
#
# Built by infra/server/compose.yaml: the folder of the build is apps/server, the files beside this one come in as `files`.

# PHP with everything the app asks for. dom, xmlreader and libxml are part of it already; the last line of this stage looks.
FROM php:8.5.13-apache-trixie AS php
COPY --from=mlocati/php-extension-installer:2.13.4 /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pcntl posix pdo_pgsql pgsql redis intl gd zip bcmath exif sodium opcache \
    && rm /usr/local/bin/install-php-extensions
RUN for name in dom xmlreader libxml zip pcntl posix pdo_pgsql redis intl gd bcmath exif sodium "Zend OPcache"; do \
        php -m | grep -qix "$name" || { echo "PHP has no $name"; exit 1; }; done
COPY --from=files php.ini /usr/local/etc/php/conf.d/zz-dorodi.ini
WORKDIR /var/www/server

# The packages, and the addresses of our pages for the browser side (Wayfinder asks the app for them).
FROM php AS code
COPY --from=composer:2.10.3 /usr/bin/composer /usr/local/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --no-progress --prefer-dist
COPY . .
# The app does not start without this key. It is for these two commands only and stays in this stage.
RUN export APP_ENV=production PIN_PEPPER_KEY=only-while-the-image-is-built-000000 \
    && mkdir -p bootstrap/cache \
    && composer dump-autoload --no-dev --optimize --no-interaction \
    && php artisan wayfinder:generate --with-form

# The files for the browser.
FROM node:24.21.0-trixie-slim AS pages
WORKDIR /var/www/server
RUN npm install --global pnpm@12.18.0
COPY package.json pnpm-lock.yaml pnpm-workspace.yaml .npmrc ./
RUN pnpm install --frozen-lockfile
COPY --from=code /var/www/server ./
# The addresses are there already, and this stage has no PHP.
RUN WAYFINDER_COMMAND=true pnpm build && test -f public/build/manifest.json

FROM php AS run
COPY --from=files apache.conf /etc/apache2/sites-available/000-default.conf
COPY --from=files --chmod=0755 start.sh /usr/local/bin/start.sh
COPY --from=code /var/www/server ./
COPY --from=pages /var/www/server/public/build public/build
# What the app writes: the shared folder of the framework, files of a local disk, and /run/dorodi, which start.sh fills anew at every start.
# Apache does not press anything: the server in front does, and only one of them may touch the ETag.
RUN a2enmod -q rewrite headers && a2dismod -q -f deflate && a2disconf -q other-vhosts-access-log \
    && echo 'Listen 8000' > /etc/apache2/ports.conf \
    && mkdir -p /run/dorodi /copies /var/films/in /var/films/out /var/films/signs /var/recordings/in /var/recordings/out /var/recordings/signs \
    && chown -R www-data:www-data storage /run/dorodi /copies /var/films /var/recordings \
    && find / -xdev -type f -perm /6000 -exec chmod a-s {} +
# Made at the start of each container, from its own environment; never shared, so an old version never meets the pages of a new one.
ENV APP_CONFIG_CACHE=/run/dorodi/config.php APP_ROUTES_CACHE=/run/dorodi/routes.php APP_EVENTS_CACHE=/run/dorodi/events.php \
    VIEW_COMPILED_PATH=/run/dorodi/views HOME=/tmp
USER www-data
EXPOSE 8000
CMD ["start.sh", "web"]
