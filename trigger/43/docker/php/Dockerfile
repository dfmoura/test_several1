# Imagem PHP CLI — Lightsail enxuto (artisan serve, ≤10 users)
# Fixo em 8.4.27 (CVE-2026-109618 / CVE-2026-109619). Não voltar à tag flutuante 8.4.
FROM php:8.4.27-cli-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
        ca-certificates git unzip curl libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev libicu-dev libonig-dev \
    && update-ca-certificates \
    && docker-php-ext-configure intl \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) pdo_mysql bcmath intl zip gd opcache pcntl \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY php.ini /usr/local/etc/php/conf.d/99-erp.ini
RUN mkdir -p /usr/local/etc/ssl
COPY openssl.cnf /usr/local/etc/ssl/openssl-erp.cnf
COPY entrypoint.sh /usr/local/bin/erp-entrypoint
# Intermediária SERPRO (AN DF-e não envia cadeia completa — leaf → AC SERPRO AR46 → GlobalSign R46).
COPY certs/*.crt /usr/local/share/ca-certificates/
RUN update-ca-certificates
ENV OPENSSL_CONF=/usr/local/etc/ssl/openssl-erp.cnf
RUN chmod +x /usr/local/bin/erp-entrypoint \
    && usermod -u 1000 www-data && groupmod -g 1000 www-data

WORKDIR /var/www/html
EXPOSE 8000
ENTRYPOINT ["erp-entrypoint"]
# --no-reload: entrypoint sincroniza apps/api/.env no boot; reload geraria restart em loop.
CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8000", "--no-reload"]
