#!/bin/sh

set -eu

port="${PORT:-10000}"
case "$port" in
    ''|*[!0-9]*)
        echo "PORT must be an integer from 1 to 65535." >&2
        exit 1
        ;;
esac

if [ "${#port}" -gt 5 ] || [ "$port" -lt 1 ] || [ "$port" -gt 65535 ]; then
    echo "PORT must be an integer from 1 to 65535." >&2
    exit 1
fi

# Render assigns PORT at runtime, so render Apache config only after validating it.
sed "s/__CLIMA_PORT__/${port}/g" /etc/apache2/ports.conf.template > /etc/apache2/ports.conf
sed "s/__CLIMA_PORT__/${port}/g" /etc/apache2/sites-available/clima.conf.template > /etc/apache2/sites-available/clima.conf
apache2ctl configtest

exec apache2-foreground
