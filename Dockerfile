FROM php:8.5-fpm-bookworm

RUN sed -i 's|http://deb.debian.org|https://deb.debian.org|g' /etc/apt/sources.list.d/debian.sources \
    && apt-get update && apt-get install -y --no-install-recommends \
    git unzip libpq-dev libzip-dev libonig-dev libfcgi-bin \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql zip mbstring pcntl \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

ARG UID=1000
ARG GID=1000
RUN groupadd --gid ${GID} stockflow \
    && useradd --uid ${UID} --gid stockflow --create-home stockflow

WORKDIR /var/www/html
USER stockflow
EXPOSE 9000
CMD ["php-fpm"]
