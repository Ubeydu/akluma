#!/usr/bin/env bash

# The Reverb websocket server for the support chat (#771). Supervisor starts this on every
# machine that runs supervisor, but Reverb belongs only on the app machine, which takes the
# browser connections and makes the broadcasts. Anywhere else it exits cleanly at once,
# which supervisor accepts (startsecs=0, exitcodes=0, autorestart=unexpected).
if [[ "${FLY_PROCESS_GROUP}" != "app" ]]; then
    echo "Reverb runs only on the app machine; nothing to do on ${FLY_PROCESS_GROUP:-unknown}."
    exit 0
fi

exec php /var/www/html/artisan reverb:start --no-interaction
