# A Flarum 2 extension by Ernest Defoe, for Anthropic's OSS Scanner. The same file sits in each of his enrolled
# extensions; it reads the package name from composer.json.
#
# /src          the extension's checkout, with its Composer dependencies (dev included: flarum/testing, PHPUnit,
#               PHPStan) installed, so its unit and integration suites run offline on SQLite: `ext-test`
# /opt/flarum   a forum built from the flarum/flarum skeleton on SQLite, with this extension installed from /src
#               through a symlinked Composer path repository (PHP edits in /src reach the forum at once) and enabled
#
# `forum-start` serves the forum at http://127.0.0.1:8080/ with PHP's built-in server (debug off, as in production);
# `forum-stop` ends it. Seeded accounts, on loopback only (the passwords are published here on purpose):
#   admin / password     administrator (fully trusted)
#   mod / password       member of the Mods group
#   alice / password     ordinary member (self-registerable)
#   bob / password       ordinary member, a second account for cross-member access checks
# Guests are anyone without a session. The forum sends no mail (mail_driver log).
FROM php:8.4-cli-bookworm

ENV DEBIAN_FRONTEND=noninteractive \
    COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_NO_INTERACTION=1 \
    COMPOSER_MEMORY_LIMIT=-1

# The base image already has PDO SQLite, mbstring, dom, fileinfo, openssl and tokenizer.
RUN apt-get update && apt-get install -y --no-install-recommends \
      ca-certificates git unzip curl jq procps sqlite3 \
      libfreetype6-dev libjpeg62-turbo-dev libpng-dev libwebp-dev libzip-dev libicu-dev libxslt1-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" gd zip intl exif bcmath pcntl xsl \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

RUN { echo 'memory_limit=512M'; \
      echo 'upload_max_filesize=16M'; \
      echo 'post_max_size=16M'; \
      echo 'error_reporting=E_ALL'; \
    } > /usr/local/etc/php/conf.d/oss-scanner.ini

# scanner contract: the checkout lives inside the image, at /src
COPY . /src
WORKDIR /src
COPY .oss-scanner/bin/ /usr/local/bin/
RUN chmod +x /usr/local/bin/ext-test /usr/local/bin/forum-start /usr/local/bin/forum-stop /usr/local/bin/forum-seed

# Composer downloads from GitHub, which sometimes answers 502/504 for a minute: try up to three times.
RUN (composer install --no-progress || (sleep 30; composer install --no-progress) || (sleep 60; composer install --no-progress)) \
    && composer clear-cache

# The forum: the skeleton, this checkout as a path repository, installed on SQLite and the extension enabled.
RUN pkg="$(jq -r .name /src/composer.json)" \
    && composer create-project --no-install --no-scripts --no-progress 'flarum/flarum:^2.0' /opt/flarum \
    && jq --arg pkg "$pkg" '.repositories = [{type: "path", url: "/src", options: {symlink: true, versions: {($pkg): "999.0.0"}}}] \
         | .require[$pkg] = "*" | ."minimum-stability" = "dev" | ."prefer-stable" = true' \
         /opt/flarum/composer.json > /tmp/composer.json \
    && mv /tmp/composer.json /opt/flarum/composer.json \
    && (composer install --no-progress --working-dir=/opt/flarum || (sleep 30; composer install --no-progress --working-dir=/opt/flarum) \
        || (sleep 60; composer install --no-progress --working-dir=/opt/flarum)) \
    && composer clear-cache \
    && mkdir -p /opt/flarum/storage \
    && jq -n '{debug: false, baseUrl: "http://127.0.0.1:8080", \
         databaseConfiguration: {driver: "sqlite", database: "storage/flarum.sqlite", prefix: ""}, \
         adminUser: {username: "admin", password: "password", email: "admin@example.com"}, \
         settings: {mail_driver: "log"}}' > /tmp/install.json \
    && cd /opt/flarum && php flarum install --file=/tmp/install.json && rm /tmp/install.json \
    && php flarum assets:publish \
    && id="$(echo "$pkg" | sed -e 's!/!-!' -e 's!flarum-ext-!!' -e 's!flarum-!!')" \
    && php flarum extension:enable "$id" \
    && php flarum migrate \
    && php flarum cache:clear \
    && forum-seed

# Checks that the forum serves pages and that the extension's suites pass offline. A failure fails the build.
RUN forum-start \
    && curl -fsS -o /dev/null http://127.0.0.1:8080/ \
    && curl -fsS -o /dev/null http://127.0.0.1:8080/api/discussions \
    && forum-stop \
    && ext-test

WORKDIR /src
CMD ["sleep", "infinity"]
