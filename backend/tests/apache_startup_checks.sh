#!/bin/sh
set -eu

ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
TMP_DIR=$(mktemp -d)
PORTS_CONF="$TMP_DIR/etc/apache2/ports.conf"
VHOST_CONF="$TMP_DIR/etc/apache2/sites-available/000-default.conf"
EVENTS="$TMP_DIR/events"

mkdir -p "$TMP_DIR/bin" "$TMP_DIR/etc/apache2/sites-available"
trap '
    rm -f "$TMP_DIR/bin/a2dismod" "$TMP_DIR/bin/a2enmod" "$TMP_DIR/bin/php" \
        "$TMP_DIR/bin/apache2" "$TMP_DIR/bin/apache2ctl" "$TMP_DIR/bin/apache2-foreground" \
        "$PORTS_CONF" "$VHOST_CONF" "$EVENTS"
    rmdir "$TMP_DIR/bin" "$TMP_DIR/etc/apache2/sites-available" \
        "$TMP_DIR/etc/apache2" "$TMP_DIR/etc" "$TMP_DIR"
' EXIT HUP INT TERM

printf 'Listen 80\n' > "$PORTS_CONF"
printf '<VirtualHost *:80>\n</VirtualHost>\n' > "$VHOST_CONF"
: > "$EVENTS"

printf '#!/bin/sh\nexit 0\n' > "$TMP_DIR/bin/a2dismod"
printf '#!/bin/sh\nexit 0\n' > "$TMP_DIR/bin/a2enmod"
printf '#!/bin/sh\nexit 0\n' > "$TMP_DIR/bin/php"
cat > "$TMP_DIR/bin/apache2" <<'EOF'
#!/bin/sh
if [ "${1:-}" = "-M" ]; then
    printf ' php_module (shared)\n rewrite_module (shared)\n'
fi
EOF
cat > "$TMP_DIR/bin/apache2ctl" <<'EOF'
#!/bin/sh
[ "${1:-}" = "configtest" ] || exit 2
grep -Fqx "Listen ${PORT}" "$APACHE_PORTS_CONF"
grep -Fqx "<VirtualHost *:${PORT}>" "$APACHE_VHOST_CONF"
printf 'configtest\n' >> "$APACHE_START_TEST_EVENTS"
[ "${APACHE_CONFIGTEST_FAIL:-0}" != "1" ]
EOF
cat > "$TMP_DIR/bin/apache2-foreground" <<'EOF'
#!/bin/sh
printf 'start\n' >> "$APACHE_START_TEST_EVENTS"
EOF
if command -v chmod >/dev/null 2>&1; then
    chmod +x "$TMP_DIR/bin/a2dismod" "$TMP_DIR/bin/a2enmod" "$TMP_DIR/bin/php" \
        "$TMP_DIR/bin/apache2" "$TMP_DIR/bin/apache2ctl" "$TMP_DIR/bin/apache2-foreground"
else
    python_command=python3
    if ! command -v "$python_command" >/dev/null 2>&1; then
        python_command=python
    fi
    "$python_command" -c 'import os, sys; [os.chmod(path, 0o755) for path in sys.argv[1:]]' \
        "$TMP_DIR/bin/a2dismod" "$TMP_DIR/bin/a2enmod" "$TMP_DIR/bin/php" \
        "$TMP_DIR/bin/apache2" "$TMP_DIR/bin/apache2ctl" "$TMP_DIR/bin/apache2-foreground"
fi

run_start() {
    test_port=$1
    test_configtest_fail=${2:-0}
    env PATH="$TMP_DIR/bin:$PATH" \
        PORT="$test_port" \
        APACHE_PORTS_CONF="$PORTS_CONF" \
        APACHE_VHOST_CONF="$VHOST_CONF" \
        APACHE_START_TEST_EVENTS="$EVENTS" \
        APACHE_CONFIGTEST_FAIL="$test_configtest_fail" \
        sh "$ROOT/backend/start.sh" >/dev/null
}

assert_config() {
    expected_port=$1
    listen_count=$(grep -Ec '^Listen [0-9]+$' "$PORTS_CONF" || true)
    vhost_count=$(grep -Ec '^<VirtualHost \*:[0-9]+>$' "$VHOST_CONF" || true)
    [ "$listen_count" -eq 1 ]
    [ "$vhost_count" -eq 1 ]
    grep -Fqx "Listen ${expected_port}" "$PORTS_CONF"
    grep -Fqx "<VirtualHost *:${expected_port}>" "$VHOST_CONF"
}

for attempt in 1 2 3 4 5; do
    run_start 8080
    assert_config 8080
done
run_start 5050
assert_config 5050
run_start 8080
assert_config 8080
awk 'NR % 2 == 1 && $0 != "configtest" { exit 1 }
     NR % 2 == 0 && $0 != "start" { exit 1 }
     END { if (NR % 2 != 0) exit 1 }' "$EVENTS"

before_ports=$(cat "$PORTS_CONF")
before_vhost=$(cat "$VHOST_CONF")
if run_start 8080oops 2>/dev/null; then
    echo "Invalid PORT was accepted." >&2
    exit 1
fi
if run_start 65536 2>/dev/null; then
    echo "Out-of-range PORT was accepted." >&2
    exit 1
fi
[ "$(cat "$PORTS_CONF")" = "$before_ports" ]
[ "$(cat "$VHOST_CONF")" = "$before_vhost" ]

: > "$EVENTS"
if run_start 8080 1 2>/dev/null; then
    echo "Apache was started after configtest failed." >&2
    exit 1
fi
[ "$(cat "$EVENTS")" = "configtest" ]

echo "Apache startup configuration checks passed."
