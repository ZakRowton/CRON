# MemoryGraph / OpenJarvis — cron scheduler only (24/7 tick loop)
FROM php:8.2-cli-bookworm

ENV MEMORYGRAPH_PHP_CLI=php \
    APACHE_DOCUMENT_ROOT=/var/www/html

RUN apt-get update \
    && apt-get install -y --no-install-recommends curl ca-certificates \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html

COPY service/ /var/www/html/
COPY entrypoint.sh /usr/local/bin/cron-entrypoint.sh
RUN chmod +x /usr/local/bin/cron-entrypoint.sh \
    && mkdir -p /var/www/html/runtime/cron \
    && useradd -r -u 33 -g www-data cronrunner 2>/dev/null || true \
    && chown -R www-data:www-data /var/www/html

USER www-data

HEALTHCHECK --interval=60s --timeout=10s --start-period=30s --retries=3 \
    CMD php /var/www/html/healthcheck.php

ENTRYPOINT ["/usr/local/bin/cron-entrypoint.sh"]
CMD ["php", "cron_daemon.php"]
