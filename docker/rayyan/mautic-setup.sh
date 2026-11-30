#!/bin/sh
# Installs Mautic on first run, otherwise applies database migrations, then
# registers plugins, creates the queue table and syncs configured roles. Meant to run once per release (for example, as a Helm hook
# Job) with config/ mounted.
#
# Environment:
#   MAUTIC_CONFIG_PARAMETERS  JSON with at least site_url, db_host, db_port,
#                             db_name, db_user and db_password (the same value
#                             the web, worker and cron containers get)
#   MAUTIC_ADMIN_EMAIL, MAUTIC_ADMIN_PASSWORD   required for a fresh install
#   MAUTIC_ADMIN_USERNAME (admin), MAUTIC_ADMIN_FIRSTNAME, MAUTIC_ADMIN_LASTNAME
#   MAUTIC_ROLES              optional JSON of roles to create or update by
#                             name (bin/console mautic:roles:sync)
#   MAUTIC_DB_SSL_CA          optional CA bundle: connect to the database over TLS
set -eu
cd /var/www/html
mautic-entrypoint true

console() {
    php bin/console --no-interaction "$@"
}

is_installed() {
    [ -s config/local.php ] && php -r '
        $parameters = [];
        include "config/local.php";
        exit(empty($parameters["site_url"]) ? 1 : 0);'
}

if is_installed; then
    echo "mautic-setup: config/local.php found, applying migrations"
    console doctrine:migrations:migrate --allow-no-migration
else
    echo "mautic-setup: no installation found, installing"
    : "${MAUTIC_ADMIN_EMAIL:?MAUTIC_ADMIN_EMAIL is required for a fresh install}"
    : "${MAUTIC_ADMIN_PASSWORD:?MAUTIC_ADMIN_PASSWORD is required for a fresh install}"
    # Read the install settings from the JSON the other containers use, so there
    # is a single source for them.
    eval "$(php -r '
        $p = json_decode(getenv("MAUTIC_CONFIG_PARAMETERS") ?: "{}", true, 512, JSON_THROW_ON_ERROR);
        foreach (["site_url", "db_host", "db_port", "db_name", "db_user", "db_password"] as $k) {
            if (!isset($p[$k]) || "" === (string) $p[$k]) {
                fwrite(STDERR, "mautic-setup: MAUTIC_CONFIG_PARAMETERS has no $k\n");
                exit(1);
            }
            echo "export INSTALL_".strtoupper($k)."=".escapeshellarg((string) $p[$k])."\n";
        }')"
    # Refuse to install into a database that already has tables: that is a
    # restored or existing installation whose config/local.php is missing, and
    # the installer would overwrite it.
    table_count="$(php -r '
        $dsn = sprintf("mysql:host=%s;port=%s;dbname=%s", getenv("INSTALL_DB_HOST"), getenv("INSTALL_DB_PORT"), getenv("INSTALL_DB_NAME"));
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        if ($ca = getenv("MAUTIC_DB_SSL_CA")) {
            $options += [Pdo\Mysql::ATTR_SSL_CA => $ca, Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT => true];
        }
        $pdo = new PDO($dsn, getenv("INSTALL_DB_USER"), getenv("INSTALL_DB_PASSWORD"), $options);
        echo $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()")->fetchColumn();')"
    if [ "$table_count" != 0 ]; then
        echo "mautic-setup: database $INSTALL_DB_NAME has $table_count tables but config/local.php is missing." >&2
        echo "mautic-setup: restore config/local.php from the existing installation, then run this again." >&2
        exit 1
    fi
    # The installer must see an uninstalled kernel: MAUTIC_CONFIG_PARAMETERS
    # carries site_url, which on its own marks Mautic as installed.
    env -u MAUTIC_CONFIG_PARAMETERS php bin/console mautic:install "$INSTALL_SITE_URL" \
        --no-interaction --force \
        --db_driver=pdo_mysql \
        --db_host="$INSTALL_DB_HOST" \
        --db_port="$INSTALL_DB_PORT" \
        --db_name="$INSTALL_DB_NAME" \
        --db_user="$INSTALL_DB_USER" \
        --db_password="$INSTALL_DB_PASSWORD" \
        --admin_username="${MAUTIC_ADMIN_USERNAME:-admin}" \
        --admin_firstname="${MAUTIC_ADMIN_FIRSTNAME:-Mautic}" \
        --admin_lastname="${MAUTIC_ADMIN_LASTNAME:-Admin}" \
        --admin_email="$MAUTIC_ADMIN_EMAIL" \
        --admin_password="$MAUTIC_ADMIN_PASSWORD"
fi

console mautic:plugins:reload
# Create the queue table now: otherwise every worker tries to create it when it
# starts, and all but one of them crash on the race.
console messenger:setup-transports
# Roles defined in configuration (JSON, matched by name).
if [ -n "${MAUTIC_ROLES:-}" ]; then
    console mautic:roles:sync
fi
echo "mautic-setup: done"
