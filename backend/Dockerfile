FROM php:8.4-fpm-alpine

# 系统依赖 + PHP 扩展（gd 用于缩略图，pdo_mysql 连 MySQL，exif 读取照片拍摄信息）
RUN apk add --no-cache libpng-dev libjpeg-turbo-dev freetype-dev libzip-dev icu-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) gd pdo_mysql zip exif bcmath opcache pcntl

# 生产可调优，本地默认即可
RUN echo "memory_limit=512M" > /usr/local/etc/php/conf.d/zz-app.ini \
    && echo "upload_max_filesize=512M" >> /usr/local/etc/php/conf.d/zz-app.ini \
    && echo "post_max_size=1024M" >> /usr/local/etc/php/conf.d/zz-app.ini \
    && echo "max_execution_time=600" >> /usr/local/etc/php/conf.d/zz-app.ini

WORKDIR /var/www/html

# 使用 www-data 用户运行
RUN chown -R www-data:www-data /var/www/html
