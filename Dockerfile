# ChatMind: PHP 8.3 + Apache. SQLite by default, data persisted in /var/www/html/storage.
FROM php:8.3-apache

RUN apt-get update \
 && apt-get install -y --no-install-recommends libzip-dev libicu-dev \
 && docker-php-ext-install zip intl pdo_mysql \
 && a2enmod rewrite headers \
 && rm -rf /var/lib/apt/lists/*

# Serve public/ only, allow .htaccess, and keep streaming responses unbuffered.
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
 && sed -ri 's!AllowOverride None!AllowOverride All!g' /etc/apache2/apache2.conf \
 && { \
      echo 'upload_max_filesize=32M'; \
      echo 'post_max_size=34M'; \
      echo 'memory_limit=512M'; \
      echo 'max_execution_time=300'; \
      echo 'output_buffering=Off'; \
      echo 'zlib.output_compression=Off'; \
      echo 'expose_php=Off'; \
    } > /usr/local/etc/php/conf.d/chatmind.ini

WORKDIR /var/www/html
COPY . .
RUN mkdir -p storage/logs && chown -R www-data:www-data storage

VOLUME ["/var/www/html/storage"]
EXPOSE 80
