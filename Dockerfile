# syntax=docker/dockerfile:1
#
# Two stages: build the player with Node, then serve everything from PHP.
# The Node toolchain does not end up in the runtime image.

# ---------------------------------------------------------------------------
# 1. Build the Vue player
# ---------------------------------------------------------------------------
FROM node:20-alpine AS player

WORKDIR /build

# Copy the manifests first: this layer is only rebuilt when dependencies
# change, not on every source edit.
COPY signage/frontend/package.json signage/frontend/package-lock.json ./
RUN npm ci

COPY signage/frontend/ ./
RUN npm run build

# ---------------------------------------------------------------------------
# 2. Runtime
# ---------------------------------------------------------------------------
FROM php:8.3-apache AS runtime

# pdo_mysql and ldap need building; mbstring and fileinfo are already compiled
# into this image.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        libldap2-dev \
        default-mysql-client \
    ; \
    docker-php-ext-configure ldap --with-ldap-lib=/usr/lib/$(dpkg-architecture -q DEB_HOST_MULTIARCH); \
    docker-php-ext-install -j"$(nproc)" pdo_mysql ldap; \
    apt-get purge -y --auto-remove libldap2-dev; \
    rm -rf /var/lib/apt/lists/*

# The document root is backend/public. conf/, lib/ and db/ stay above it.
ENV APACHE_DOCUMENT_ROOT=/var/www/signage/backend/public
RUN set -eux; \
    a2enmod rewrite headers; \
    sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' \
        /etc/apache2/sites-available/*.conf \
        /etc/apache2/apache2.conf; \
    printf '<Directory ${APACHE_DOCUMENT_ROOT}>\n\
    Options -Indexes +FollowSymLinks\n\
    AllowOverride All\n\
    Require all granted\n\
</Directory>\n' > /etc/apache2/conf-available/signage.conf; \
    a2enconf signage

# Media files are large; the defaults (2M) would reject almost everything.
RUN { \
        echo 'upload_max_filesize = 512M'; \
        echo 'post_max_size = 512M'; \
        echo 'memory_limit = 256M'; \
        echo 'max_execution_time = 300'; \
        echo 'expose_php = Off'; \
    } > /usr/local/etc/php/conf.d/signage.ini

WORKDIR /var/www/signage

COPY signage/backend/ ./backend/
COPY --from=player /build/dist/ ./backend/public/tv/

# uploads/ is a volume in compose, but create it here too so the image runs
# standalone. www-data must be able to write to it.
RUN set -eux; \
    mkdir -p backend/public/uploads; \
    chown -R www-data:www-data backend/public/uploads; \
    chmod 755 backend/public/uploads

COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
    CMD php -r 'exit(@file_get_contents("http://127.0.0.1/api/playlist.php") === false ? 1 : 0);'

ENTRYPOINT ["entrypoint.sh"]
CMD ["apache2-foreground"]
