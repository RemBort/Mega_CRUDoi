FROM php:8.2-apache

# Устанавливаем зависимости для SQLite и включаем нужные расширения
RUN apt-get update \
    && apt-get install -y --no-install-recommends libsqlite3-dev \
    && docker-php-ext-install pdo pdo_sqlite \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/* \
    && { \
        echo "upload_max_filesize=60M"; \
        echo "post_max_size=60M"; \
        echo "max_file_uploads=50"; \
        echo "memory_limit=256M"; \
    } > /usr/local/etc/php/conf.d/uploads.ini

WORKDIR /var/www/html

COPY src/ /var/www/html/

EXPOSE 80

