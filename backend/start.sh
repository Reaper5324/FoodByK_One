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
listen_count=$(grep -Ec '^[[:space:]]*Listen[[:space:]]+[0-9]+[[:space:]]*$' "$PORTS_CONF" || true)
vhost_count=$(grep -Ec '^[[:space:]]*<VirtualHost[[:space:]]+\*:[0-9]+>[[:space:]]*$' "$VHOST_CONF" || true)
if [ "$listen_count" -ne 1 ] || [ "$vhost_count" -ne 1 ]; then
    echo "Expected exactly one numeric Listen directive and one numeric default VirtualHost directive." >&2
    exit 1
fi

sed -i -E "s|^[[:space:]]*Listen[[:space:]]+[0-9]+[[:space:]]*$|Listen ${PORT}|" "$PORTS_CONF"
sed -i -E "s|^[[:space:]]*<VirtualHost[[:space:]]+\\*:[0-9]+>[[:space:]]*$|<VirtualHost *:${PORT}>|" "$VHOST_CONF"
grep -Fqx "Listen ${PORT}" "$PORTS_CONF"
grep -Fqx "<VirtualHost *:${PORT}>" "$VHOST_CONF"

echo "=== PORTS.CONF ==="
cat "$PORTS_CONF"

echo "=== VHOST CONFIG ==="
cat "$VHOST_CONF"

a2dismod mpm_event 2>/dev/null || true
a2dismod mpm_worker 2>/dev/null || true

# Explicitly ensure only prefork is active
a2enmod mpm_prefork

echo "=== PHP CHECK ==="
php -v
echo "=== APACHE MODULES ==="
apache2 -M 2>&1 | grep -E "php|rewrite"

apache2ctl configtest

# Hand execution off to the default Apache foreground process
exec apache2-foreground
