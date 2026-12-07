# snappdf demo server: build from the repo root with `docker build -f demo/Dockerfile .`
FROM php:8.4-cli-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends chromium fonts-liberation fonts-noto-color-emoji libzip-dev unzip \
    && docker-php-ext-install zip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
COPY composer.json snappdf ./
COPY src ./src
RUN composer install --no-dev --no-interaction --no-progress --optimize-autoloader
COPY demo ./demo

ENV SNAPPDF_EXECUTABLE_PATH=/usr/bin/chromium \
    SNAPPDF_SKIP_DOWNLOAD=true \
    PHP_CLI_SERVER_WORKERS=8

RUN useradd --create-home app
USER app

EXPOSE 8080
CMD ["php", "-d", "upload_max_filesize=5M", "-d", "post_max_size=21M", "-d", "memory_limit=256M", "-d", "display_errors=0", "-d", "log_errors=1", "-S", "0.0.0.0:8080", "-t", "demo", "demo/index.php"]
