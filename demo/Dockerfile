# Public demo image: Drupal 11 + MCP Gateway + seeded demo content on SQLite.
#
#   docker build -f demo/Dockerfile -t mcp-gateway-demo .
#   docker run -p 8080:8080 -e ADMIN_PASS=change-me mcp-gateway-demo
#
# The site is rebuilt from the seed every time the container starts, so a
# hosted demo resets itself on each restart or redeploy.
FROM php:8.3-cli

RUN apt-get update \
 && apt-get install -y --no-install-recommends git unzip libsqlite3-dev libpng-dev libjpeg-dev libfreetype6-dev libzip-dev \
 && docker-php-ext-configure gd --with-freetype --with-jpeg \
 && docker-php-ext-install -j"$(nproc)" gd pdo_sqlite zip opcache \
 && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

ENV COMPOSER_ALLOW_SUPERUSER=1 SITE=/srv/site
COPY . /src/mcp_gateway
# Download Drupal at build time; the site itself is installed at start.
RUN composer create-project --no-interaction drupal/recommended-project:^11 $SITE \
 && composer --working-dir=$SITE require --no-interaction drush/drush

EXPOSE 8080
CMD ["/src/mcp_gateway/demo/start.sh"]
