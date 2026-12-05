# Base Debian (et non Alpine) : sur Alpine, pdo_pgsql tire postgresql-dev, qui
# entraîne clang + llvm (plusieurs centaines de Mo) à télécharger à chaque build.
FROM php:8.3-fpm-bookworm

COPY --from=mlocati/php-extension-installer:latest /usr/bin/install-php-extensions /usr/local/bin/
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip curl \
    && install-php-extensions pdo_pgsql redis intl zip bcmath opcache pcntl \
    && rm -rf /var/lib/apt/lists/*

# Aligne www-data sur l'utilisateur hôte pour que les fichiers du bind mount restent modifiables.
ARG UID=1000
ARG GID=1000
RUN groupmod -o -g ${GID} www-data && usermod -o -u ${UID} -g ${GID} www-data

COPY php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY opcache.ini /usr/local/etc/php/conf.d/zz-opcache.ini

WORKDIR /var/www/html
USER www-data
