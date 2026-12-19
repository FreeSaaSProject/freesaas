#!/bin/bash
set -euo pipefail

php /var/www/html/docker/configure.php

chown -R www-data:www-data \
  /var/www/html/cfg \
  /var/www/html/var \
  /var/www/html/log \
  /var/www/html/assets/uploads \
  2>/dev/null || true

exec apache2-foreground
