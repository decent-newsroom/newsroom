# Versions
FROM dunglas/frankenphp:1.14.0-php8.5@sha256:b8e0919047838ea32771ef573d74df9a9128de1e908a999366e26c11bc6e7ba4 AS frankenphp_upstream

# Rebuild the upstream binary with the rate-limit module using the matching PHP builder.
FROM dunglas/frankenphp:1.14.0-builder-php8.5@sha256:4b895befe7234de8826b4d8ab5e93af4ba00ed28b5200baea2edf20a056c1972 AS frankenphp_builder

WORKDIR /go/src/app/caddy/frankenphp

RUN set -eux; \
	printf '%s\n' 'package main' '' 'import _ "github.com/mholt/caddy-ratelimit"' > ratelimit.go; \
	../../go.sh get github.com/mholt/caddy-ratelimit@5625512f24f6f59d6f64fb3aafe5eecff0b286db; \
	frankenphp_version="$(go list -m -f '{{.Version}}' github.com/dunglas/frankenphp)"; \
	../../go.sh build -buildvcs=false -o /usr/local/bin/frankenphp \
		-ldflags "-w -s \
			-X 'github.com/caddyserver/caddy/v2.CustomVersion=FrankenPHP $frankenphp_version PHP $PHP_VERSION Caddy' \
			-X 'github.com/caddyserver/caddy/v2.CustomBinaryName=frankenphp' \
			-X 'github.com/caddyserver/caddy/v2/modules/caddyhttp.ServerHeader=FrankenPHP Caddy'" .

# The different stages of this Dockerfile are meant to be built into separate images
# https://docs.docker.com/develop/develop-images/multistage-build/#stop-at-a-specific-build-stage
# https://docs.docker.com/compose/compose-file/#target


# PHP dependencies shared by Newsroom and the standalone Books API.
FROM frankenphp_upstream AS frankenphp_dependencies
WORKDIR /app

RUN php -r 'if (PHP_VERSION_ID < 80512 || PHP_VERSION_ID >= 80600) { fwrite(STDERR, "PHP 8.5.12 or later on the 8.5 branch is required; found ".PHP_VERSION.".\n"); exit(1); }'

# persistent / runtime deps
# hadolint ignore=DL3008
RUN apt-get update && apt-get install -y --no-install-recommends \
	acl \
	ca-certificates \
	cron \
	curl \
	gettext \
	&& rm -rf /var/lib/apt/lists/*

RUN set -eux; \
	install-php-extensions \
		@composer \
		apcu \
		intl \
		opcache \
		zip \
        gmp \
        gd \
        redis \
        pcntl \
        sodium \
        ffi \
	;

# https://getcomposer.org/doc/03-cli.md#composer-allow-superuser
ENV COMPOSER_ALLOW_SUPERUSER=1

ENV PHP_INI_SCAN_DIR=":$PHP_INI_DIR/app.conf.d"

###> recipes ###
###> doctrine/doctrine-bundle ###
RUN install-php-extensions pdo pdo_pgsql
###< doctrine/doctrine-bundle ###
###< recipes ###

# Newsroom web and worker image.
FROM frankenphp_dependencies AS frankenphp_base

COPY --from=frankenphp_builder /usr/local/bin/frankenphp /usr/local/bin/frankenphp
RUN setcap cap_net_bind_service=+ep /usr/local/bin/frankenphp \
	&& frankenphp list-modules | grep -Fx http.handlers.rate_limit

COPY --link frankenphp/conf.d/10-app.ini $PHP_INI_DIR/app.conf.d/
COPY --link --chmod=755 frankenphp/docker-entrypoint.sh /usr/local/bin/docker-entrypoint
COPY --link frankenphp/Caddyfile /etc/frankenphp/Caddyfile

ENTRYPOINT ["docker-entrypoint"]

HEALTHCHECK --start-period=180s --interval=10s --timeout=5s --retries=5 \
	CMD test -f /tmp/newsroom-ready || exit 1
CMD [ "frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile" ]

# Dev FrankenPHP image
FROM frankenphp_base AS frankenphp_dev

ENV APP_ENV=dev XDEBUG_MODE=off

RUN mv "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"

RUN set -eux; \
	install-php-extensions \
		xdebug \
	;

COPY --link frankenphp/conf.d/20-app.dev.ini $PHP_INI_DIR/app.conf.d/

CMD [ "frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile", "--watch" ]

# Standalone Books HTTP service. Use the upstream FrankenPHP binary and entrypoint.
FROM frankenphp_dependencies AS books_api

ENV APP_ENV=prod APP_DEBUG=0 XDG_CONFIG_HOME=/tmp XDG_DATA_HOME=/tmp

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY --link composer.* symfony.* ./
COPY --link packages/unfold-bundle/composer.json packages/unfold-bundle/composer.json

RUN --mount=type=cache,target=/tmp/composer-cache \
	COMPOSER_CACHE_DIR=/tmp/composer-cache composer install \
		--no-dev \
		--prefer-dist \
		--no-progress \
		--no-interaction \
		--no-scripts \
		--no-autoloader

COPY --link src/Api/Books/ src/Api/Books/
COPY --link packages/unfold-bundle/src/ packages/unfold-bundle/src/
COPY --link src/BooksApiHealthController.php src/BooksApiKernel.php src/
COPY --link src/EventSubscriber/McpAnalyticsSubscriber.php src/EventSubscriber/
COPY --link src/Service/Admin/McpAnalytics.php src/Service/Admin/
COPY --link src/Factory/RedisFactory.php src/Factory/
COPY --link config/books_runtime/ config/books_runtime/
COPY --link books-service/ books-service/

RUN composer dump-autoload --classmap-authoritative --no-dev \
	&& install -d -o www-data -g www-data /app/var/cache/books_api /var/lib/books-api \
	&& install -d -m 0700 -o www-data -g www-data /var/lib/books-api/rate-limit

USER www-data
EXPOSE 8080
HEALTHCHECK --start-period=15s --interval=10s --timeout=3s --retries=3 \
	CMD curl --fail --silent --show-error --max-time 2 http://127.0.0.1:8080/healthz >/dev/null
CMD [ "frankenphp", "run", "--config", "/app/books-service/Caddyfile", "--adapter", "caddyfile" ]

# Prod FrankenPHP image
FROM frankenphp_base AS frankenphp_prod

ENV APP_ENV=prod
ARG SWC_VERSION=v1.16.22

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY --link frankenphp/conf.d/20-app.prod.ini $PHP_INI_DIR/app.conf.d/

RUN set -eux; \
	arch="$(uname -m)"; \
	case "$arch" in \
		x86_64|amd64) swc_target="swc-linux-x64-gnu" ;; \
		aarch64|arm64) swc_target="swc-linux-arm64-gnu" ;; \
		*) echo "Unsupported SWC architecture: $arch" >&2; exit 1 ;; \
	esac; \
	curl -fL \
		--retry 5 \
		--retry-delay 5 \
		--retry-all-errors \
		--connect-timeout 20 \
		--max-time 300 \
		-o /usr/local/bin/swc \
		"https://github.com/swc-project/swc/releases/download/${SWC_VERSION}/${swc_target}"; \
	chmod +x /usr/local/bin/swc; \
	/usr/local/bin/swc --version

# prevent the reinstallation of vendors at every changes in the source code
COPY --link composer.* symfony.* ./
COPY --link packages/unfold-bundle/composer.json packages/unfold-bundle/composer.json

RUN --mount=type=cache,target=/tmp/composer-cache \
	set -eux; \
	COMPOSER_CACHE_DIR=/tmp/composer-cache composer install \
		--no-dev \
		--prefer-dist \
		--no-progress \
		--no-interaction \
		--no-scripts \
		--no-autoloader

# copy sources
COPY --link . ./
RUN rm -Rf frankenphp/

RUN set -eux; \
	mkdir -p var/cache var/log; \
	sync; \
	composer dump-autoload --classmap-authoritative --no-dev; \
	composer dump-env prod; \
	composer run-script --no-dev post-install-cmd; \
	chmod +x bin/console; sync; \
	php bin/console cache:warmup --env=prod; \
	php bin/console asset-map:compile --env=prod --no-interaction
