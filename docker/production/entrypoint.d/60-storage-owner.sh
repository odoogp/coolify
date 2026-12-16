#!/bin/sh
# The container starts as root (s6 init). Files that root processes created in
# storage before (logs, cache, compiled views) block php-fpm (www-data) from
# writing them, e.g. "laravel.log could not be opened in append mode".
chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache 2>/dev/null || true
