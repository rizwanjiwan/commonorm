FROM php:8.5-cli

# Add the MySQL PDO driver and OpenSSL for disposable database TLS test certificates.
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip openssl \
    && docker-php-ext-install -j2 pdo_mysql \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
CMD ["sh", "-c", "composer install --no-interaction --prefer-dist && php vendor/bin/phpunit"]
