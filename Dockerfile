FROM php:8.4-apache
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Install cron, timezone data, and PHP extensions.
RUN apt-get update \
    && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
        cron \
        tzdata \
        git \
        unzip \
        libzip-dev \
        libcurl4-openssl-dev \
        libpq-dev \
    && docker-php-ext-install zip curl pdo_pgsql \
    && rm -rf /var/lib/apt/lists/*

# Configure Apache on Render's expected port and enable security headers.
RUN a2enmod headers expires rewrite \
    && sed -i 's/Listen 80/Listen 10000/' /etc/apache2/ports.conf \
    && sed -i 's/<VirtualHost \*:80>/<VirtualHost *:10000>/' /etc/apache2/sites-available/000-default.conf \
    && printf '%s\n' \
        'Header always set X-Content-Type-Options "nosniff"' \
        'Header always set X-Frame-Options "SAMEORIGIN"' \
        'Header always set Referrer-Policy "strict-origin-when-cross-origin"' \
        'Header always set Strict-Transport-Security "max-age=31536000; includeSubDomains"' \
        > /etc/apache2/conf-available/pmsched-security.conf \
    && a2enconf pmsched-security \
    && printf '\nDirectoryIndex index.php\n<Directory /var/www/html>\nAllowOverride All\nRequire all granted\n</Directory>\n' >> /etc/apache2/apache2.conf

# Allow PM procedure PDF uploads (app limit is 10 MB).
RUN printf '%s\n' 'upload_max_filesize=12M' 'post_max_size=14M' > /usr/local/etc/php/conf.d/pm-uploads.ini

WORKDIR /var/www/html
COPY PMsched.php /var/www/html/index.php
COPY login-background.webp /var/www/html/login-background.webp
COPY composer.json /var/www/html/composer.json
RUN composer install --no-dev --prefer-dist --no-interaction --classmap-authoritative --working-dir=/var/www/html
# Generate rewrite rules during the image build.
RUN printf '%s\n' 'RewriteEngine On' 'RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]' 'RewriteRule ^api/machines/?$ index.php?api=machines [QSA,L]' 'RewriteRule ^api/machines/([^/]+)/?$ index.php?api=machine&machine_id=$1 [B,QSA,L]' > /var/www/html/.htaccess
RUN mkdir -p /var/data
COPY database.php /var/www/html/database.php
COPY database-bootstrap.php /var/www/html/database-bootstrap.php
COPY pm_schedule_data.json /var/www/html/pm_schedule_data.json
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh

RUN chmod +x /usr/local/bin/docker-entrypoint.sh \
    && chown -R www-data:www-data /var/www/html /var/data

ENV PORT=10000
ENV PM_TIMEZONE=Asia/Kolkata
EXPOSE 10000
ENTRYPOINT ["/usr/local/bin/docker-entrypoint.sh"]
CMD ["apache2-foreground"]
