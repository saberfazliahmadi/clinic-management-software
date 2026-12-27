# The application for docker-compose.yml. Only for the demo on your own computer, not for a public server

FROM composer:2.11.4 AS packages
WORKDIR /app
COPY composer.json composer.lock ./
COPY AppEHR AppEHR
RUN composer install --no-dev --no-interaction --no-progress --no-scripts --no-autoloader --prefer-dist
COPY app app
COPY database database
RUN composer dump-autoload --no-dev --optimize --no-scripts

FROM php:8.4.29-apache-trixie
RUN docker-php-ext-install pdo_mysql \
    && docker-php-ext-enable opcache \
    && a2enmod rewrite \
    # No access log, because the address of a search holds what was typed. This file of Debian would write one for every site
    && a2disconf other-vhosts-access-log \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    # A port above 1024, so that the web server needs no rights of root
    && sed -i 's/^Listen 80$/Listen 8080/' /etc/apache2/ports.conf
COPY docker/app/php.ini "$PHP_INI_DIR/conf.d/demo.ini"
COPY docker/app/apache.conf /etc/apache2/sites-available/000-default.conf
COPY --chmod=755 docker/app/make-demo-secrets.sh docker/app/start-app.sh /usr/local/bin/

COPY . .
COPY --from=packages /app/vendor vendor
# Only these folders can be written. A new volume takes over the owner of its folder in the image
RUN mkdir -p /demo-secrets/app /demo-secrets/database /demo-secrets/ai bootstrap/cache storage/logs \
        storage/app/private storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views \
    && chown -R www-data:www-data /demo-secrets bootstrap/cache storage
USER www-data
RUN php artisan package:discover

EXPOSE 8080
ENTRYPOINT ["start-app.sh"]
