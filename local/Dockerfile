# The application image: php-fpm plus the CLI tooling (console, composer,
# phpunit) that is run against the same code and the same extension set.
#
# PHP 7.4 is the newest runtime this Symfony 3.4 app supports - it predates
# PHP 8 - and is not available via Homebrew on macOS, which is why everything
# runs in a container rather than on the host.
FROM php:7.4-fpm

# Debian 11 (bullseye) is end-of-life, so deb.debian.org no longer serves its
# security pocket. Everything moves to archive.debian.org.
RUN printf '%s\n' \
        'deb http://archive.debian.org/debian bullseye main' \
        'deb http://archive.debian.org/debian-security bullseye-security main' \
        'deb http://archive.debian.org/debian bullseye-updates main' \
        > /etc/apt/sources.list \
    && printf 'Acquire::Check-Valid-Until "false";\n' > /etc/apt/apt.conf.d/99no-check-valid

# ffmpeg is for App\Media\FrameGrabber: a picture for a programme that has
# none, taken from the video or audio uploaded to it. Without it uploads still
# work; they just do not come with a picture.
RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip libicu-dev libzip-dev zlib1g-dev \
        ffmpeg \
    && docker-php-ext-configure intl \
    && docker-php-ext-install -j"$(nproc)" intl pdo_mysql zip opcache \
    && pecl install redis-5.3.7 apcu-5.1.23 \
    && docker-php-ext-enable redis apcu \
    && rm -rf /var/lib/apt/lists/*

# Composer 2.2 LTS (still supports PHP 7.4). Composer 1 can no longer be used:
# packagist.org dropped Composer 1 support, and composer 1.10 calls
# curl_multi_setopt(CURLPIPE_HTTP1), which modern libcurl rejects.
# Run it with --no-plugins, because this project's symfony/flex v1.1.1 is a
# Composer 1-only plugin. See "Composer, always" in local/README.md.
RUN curl -sS https://getcomposer.org/download/2.2.25/composer.phar \
        -o /usr/local/bin/composer \
    && chmod +x /usr/local/bin/composer

# composer.lock records git@github.com: source URLs for the bbc/* packages, and
# this container has no SSH access to GitHub. These repos are public over HTTPS.
RUN git config --global url."https://github.com/".insteadOf "git@github.com:" \
    && git config --global --add url."https://github.com/".insteadOf "ssh://git@github.com/"

COPY php/app.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY php-fpm/zz-app.conf /usr/local/etc/php-fpm.d/zz-app.conf
COPY docker-entrypoint.sh /usr/local/bin/app-entrypoint

RUN chmod +x /usr/local/bin/app-entrypoint

WORKDIR /app

ENTRYPOINT ["app-entrypoint"]
CMD ["php-fpm"]
