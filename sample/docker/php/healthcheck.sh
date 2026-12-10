#!/bin/sh
# php healthcheck: passes when FPM answers its own /ping with "pong", and
# checks nothing else (nginx, ws and cron wait on php being healthy).
# cgi-fcgi forwards its environment to FPM as FastCGI params, and FPM drops
# the connection once they pass ~8 KB, so it runs with an empty environment.

out=$(env -i SCRIPT_NAME=/ping SCRIPT_FILENAME=/ping REQUEST_METHOD=GET \
    cgi-fcgi -bind -connect 127.0.0.1:9000 2>&1)
rc=$?

case $out in
    *pong*) exit 0 ;;
esac

echo "cgi-fcgi rc=${rc}: $(printf '%s' "$out" | head -c 300)" >&2
exit 1
