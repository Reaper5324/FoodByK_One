#!/bin/sh
set -eu

# Dynamic port binding for Railway
PORT="${PORT:-80}"
case "$PORT" in
    ''|*[!0-9]*) echo "PORT must be an integer between 1 and 65535." >&2; exit 1 ;;
esac
if [ "${#PORT}" -gt 5 ] || [ "$PORT" -lt 1 ] || [ "$PORT" -gt 65535 ]; then
    echo "PORT must be an integer between 1 and 65535." >&2
    exit 1
fi

PORTS_CONF="${APACHE_PORTS_CONF:-/etc/apache2/ports.conf}"
VHOST_CONF="${APACHE_VHOST_CONF:-/etc/apache2/sites-available/000-default.conf}"

# Idempotently set Listen port (safe across container restarts)
printf 'Listen %s\n' "$PORT" > "$PORTS_CONF"

# Idempotently update VirtualHost port (matches any numeric port or ${PORT})
sed -i -E "s|<VirtualHost \*:[0-9]+>|<VirtualHost *:${PORT}>|g" "$VHOST_CONF"

echo "=== PORTS.CONF ==="
cat "$PORTS_CONF"

echo "=== VHOST CONFIG ==="
cat "$VHOST_CONF"

a2dismod mpm_event 2>/dev/null || true
a2dismod mpm_worker 2>/dev/null || true
a2enmod mpm_prefork

echo "=== PHP CHECK ==="
php -v
echo "=== APACHE MODULES ==="
apache2 -M 2>&1 | grep -E "php|rewrite"

apache2ctl configtest

exec apache2-foreground
