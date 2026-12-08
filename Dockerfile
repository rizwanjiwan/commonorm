FROM php:8.5-cli

# The PHP image already supplies XML, mbstring, and SQLite. Add the MySQL PDO driver.
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && docker-php-ext-install -j2 pdo_mysql \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
CMD ["sh", "-c", "composer install --no-interaction --prefer-dist && php vendor/bin/phpunit"]
