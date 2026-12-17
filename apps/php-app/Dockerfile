# Estágio 1: compila a extensão pdo_pgsql (precisa de headers e compilador)
FROM php:8.3-apache AS build
RUN apt-get update \
 && apt-get install -y --no-install-recommends libpq-dev \
 && docker-php-ext-install pdo_pgsql

# Estágio 2: imagem final só com a lib de runtime, sem compilador nem headers
FROM php:8.3-apache
RUN apt-get update \
 && apt-get install -y --no-install-recommends libpq5 \
 && rm -rf /var/lib/apt/lists/* \
 && a2enmod rewrite remoteip \
 && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
# A imagem oficial vem SEM php.ini: display_errors cai em STDOUT e o aviso vai para o usuário.
COPY --from=build /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=build /usr/local/etc/php/conf.d/docker-php-ext-pdo_pgsql.ini /usr/local/etc/php/conf.d/
COPY conf/uploads.ini /usr/local/etc/php/conf.d/
COPY conf/lab.conf /etc/apache2/conf-enabled/
COPY index.php lento.php .htaccess /var/www/html/
RUN mkdir -p /dados/uploads && chown www-data:www-data /dados/uploads
HEALTHCHECK --interval=15s --timeout=3s --retries=3 \
  CMD curl -fsS http://localhost/ -o /dev/null || exit 1
