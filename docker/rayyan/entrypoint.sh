#!/bin/sh
# Prepares writable paths, then runs the given command (Apache by default).
set -eu
cd /var/www/html

# Empty volumes mounted over these paths start without the directories Mautic
# expects; the rest of var/ is container-local.
for dir in config media/files media/images var/cache var/logs var/tmp var/import var/spool; do
    mkdir -p "$dir"
done

exec "$@"
