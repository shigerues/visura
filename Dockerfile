FROM php:8.2-apache

# Dependensi sistem untuk GD (WebP/JPEG/PNG/FreeType) dan FFmpeg (kompresi video)
RUN apt-get update && apt-get install -y --no-install-recommends \
    libpng-dev \
    libjpeg-dev \
    libwebp-dev \
    libfreetype6-dev \
    ffmpeg \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql gd exif \
    && rm -rf /var/lib/apt/lists/*

# Aktifkan modul Apache yang dibutuhkan (.htaccess, header, reverse proxy)
RUN a2enmod rewrite headers remoteip \
    && echo "ServerName localhost" >> /etc/apache2/apache2.conf \
    && printf '%s\n' \
        '<Directory /var/www/html>' \
        '    AllowOverride All' \
        '    Require all granted' \
        '</Directory>' \
        > /etc/apache2/conf-available/visura.conf \
    && a2enconf visura

# Pengaturan PHP produksi & batas unggah video (maks. 100 MB)
RUN printf '%s\n' \
        'upload_max_filesize = 120M' \
        'post_max_size = 128M' \
        'max_execution_time = 600' \
        'memory_limit = 256M' \
        'display_errors = Off' \
        'log_errors = On' \
        'error_log = /dev/stderr' \
        'expose_php = Off' \
        > /usr/local/etc/php/conf.d/visura.ini

# Salin kode aplikasi ke DocumentRoot Apache
WORKDIR /var/www/html
COPY . /var/www/html/

# Gunakan config.example.php sebagai config.php (karena config.php diabaikan .gitignore)
RUN if [ ! -f /var/www/html/config.php ] && [ -f /var/www/html/config.example.php ]; then \
        cp /var/www/html/config.example.php /var/www/html/config.php; \
    fi

# Simpan salinan awal folder uploads (untuk seed otomatis jika Volume kosong dipasang)
RUN mkdir -p /var/www/html/uploads/media \
        /var/www/html/uploads/thumb \
        /var/www/html/uploads/video \
        /var/www/html/uploads/avatar \
        /var/www/html/uploads/mid \
    && cp -a /var/www/html/uploads /opt/visura-uploads-seed \
    && printf '%s\n' \
        'Options -Indexes -ExecCGI' \
        '<FilesMatch "\.(php|phtml|php[3-8]|phar)$">' \
        '    Require all denied' \
        '</FilesMatch>' \
        > /etc/visura-uploads.htaccess

# Script startup: siapkan folder uploads, izin tulis www-data, $PORT dinamis Railway, dan pastikan hanya mpm_prefork aktif
RUN printf '%s\n' \
        '#!/bin/sh' \
        'set -e' \
        'mkdir -p /var/www/html/uploads/media /var/www/html/uploads/thumb /var/www/html/uploads/video /var/www/html/uploads/avatar /var/www/html/uploads/mid' \
        'if [ ! -f /var/www/html/uploads/.seeded ] && [ -z "$(ls -A /var/www/html/uploads/media 2>/dev/null)" ]; then' \
        '    cp -r /opt/visura-uploads-seed/. /var/www/html/uploads/ || true' \
        '    touch /var/www/html/uploads/.seeded' \
        'fi' \
        'if [ ! -f /var/www/html/uploads/.htaccess ]; then' \
        '    cp /etc/visura-uploads.htaccess /var/www/html/uploads/.htaccess' \
        'fi' \
        'chown -R www-data:www-data /var/www/html/uploads' \
        'P="${PORT:-80}"' \
        'sed -i -E "s/^Listen [0-9]+/Listen ${P}/" /etc/apache2/ports.conf' \
        'sed -i -E "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${P}>/" /etc/apache2/sites-available/000-default.conf' \
        'a2dismod mpm_event mpm_worker 2>/dev/null || true' \
        'a2enmod mpm_prefork 2>/dev/null || true' \
        'exec apache2-foreground' \
        > /usr/local/bin/start-visura.sh \
    && chmod +x /usr/local/bin/start-visura.sh

EXPOSE 80
CMD ["/usr/local/bin/start-visura.sh"]
