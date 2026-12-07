# LITERP — PHP CLI (artisan serve + worker + scheduler)
# Pin ≥ 8.4.27 = fix CVE-2026-109618 / 109619 (PHP2Shell). Não baixar a linha.
# Mitigação CVE-2026-115560: session.upload_progress.enabled=0 em php.ini / php.prod.ini.
# Host Lightsail kernel (CVE-2026-98432): docs/ops/CVE_LIGHTSAIL_PHP_KERNEL.md — não é PHP.
FROM php:8.4.27-cli-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip curl libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev \
        libicu-dev libonig-dev $PHPIZE_DEPS \
    && docker-php-ext-configure intl \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) pdo_mysql bcmath intl zip gd opcache pcntl \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apt-get purge -y --auto-remove $PHPIZE_DEPS \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY php.ini /usr/local/etc/php/conf.d/99-literp.ini
RUN mkdir -p /usr/local/etc/ssl
COPY openssl.cnf /usr/local/etc/ssl/openssl-literp.cnf
COPY entrypoint.sh /usr/local/bin/literp-entrypoint
ENV OPENSSL_CONF=/usr/local/etc/ssl/openssl-literp.cnf
RUN chmod +x /usr/local/bin/literp-entrypoint \
    && usermod -u 1000 www-data && groupmod -g 1000 www-data

WORKDIR /var/www/html
EXPOSE 8000
ENTRYPOINT ["literp-entrypoint"]
CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8000", "--no-reload"]
