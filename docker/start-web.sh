#!/bin/sh
set -e

# PHP-FPM e nginx no mesmo container. O PHP-FPM fica em primeiro plano (-F)
# num processo de fundo para manter o stderr do container — é por lá que
# saem os logs do Laravel (LOG_CHANNEL=stderr). Se ele cair, o /up passa a
# falhar e o health check reinicia o container.
php-fpm -F &
exec nginx -g 'daemon off;'
