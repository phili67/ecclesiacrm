ARG PHP_IMAGE
FROM ${PHP_IMAGE}

RUN apt-get update && apt-get install -y --no-install-recommends \
      libicu-dev libzip-dev libonig-dev libcurl4-openssl-dev libsqlite3-dev \
      libfreetype6-dev libjpeg62-turbo-dev libpng-dev libmagickwand-dev \
      imagemagick ghostscript poppler-utils fonts-liberation locales \
      libreoffice-writer libreoffice-calc libreoffice-impress \
    && rm -rf /var/lib/apt/lists/*

RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j2 bcmath calendar curl exif gd gettext intl mbstring mysqli pdo_mysql pdo_sqlite zip \
    && pecl install imagick-3.8.1 \
    && docker-php-ext-enable imagick \
    && a2enmod rewrite headers \
    && sed -i 's/Listen 80/Listen 8080/' /etc/apache2/ports.conf

COPY apache.conf /etc/apache2/sites-enabled/000-default.conf
COPY php.ini /usr/local/etc/php/conf.d/ecclesiacrm.ini
USER www-data
