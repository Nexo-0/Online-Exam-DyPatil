# DY Patil Polytechnic, Ambi — Online Examination System
# Single-instance production PHP 8.2 + Apache container image.
# Note: install.php is intentionally excluded via .dockerignore.

FROM php:8.2.27-apache-bookworm

# Install required PHP extensions (pdo, json, openssl, fileinfo are built into PHP 8.2)
RUN apt-get update \
    && apt-get install -y --no-install-recommends libonig-dev curl \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql mbstring opcache \
    && a2enmod rewrite headers \
    && apt-get purge -y --auto-remove libonig-dev \
    && rm -rf /var/lib/apt/lists/*

# Hardened PHP & Apache production configs
COPY docker/php-prod.ini /usr/local/etc/php/conf.d/zz-oes-prod.ini
COPY docker/apache-vhost.conf /etc/apache2/sites-available/000-default.conf

WORKDIR /var/www/html

# Copy application source (secrets, dumps, CSVs, and install.php excluded by .dockerignore)
COPY . /var/www/html/

RUN rm -rf /var/www/html/docker \
    && mkdir -p /var/www/html/uploads /var/www/html/config \
    && chown -R www-data:www-data /var/www/html \
    && find /var/www/html -type d -exec chmod 750 {} \; \
    && find /var/www/html -type f -exec chmod 640 {} \; \
    && chmod 770 /var/www/html/uploads

EXPOSE 80

HEALTHCHECK --interval=30s --timeout=5s --start-period=15s --retries=3 \
    CMD curl -fsS http://127.0.0.1/health.php | grep -q '"ok":true' || exit 1
