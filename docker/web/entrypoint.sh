#!/bin/sh
set -eo pipefail

ENVSUBST_VARS='$DB_HOST $DB_PORT $DB_TYPE $DB_NAME $DB_USER $DB_PASSWORD $SITE_URL $SMTP_FROM $SMTP_HOST $SMTP_PORT $SMTP_USER $SMTP_PASSWORD $SMTP_DEFAULT_TO $SMTP_ENCRYPT $BEANSTALK_HOST $BEANSTALK_QUEUE_NAME $GITHUB_TOKEN'

# Check external services (db, queue) on ready
wait_for_external_services() {
    local BEANSTALK_DEFAULT_PORT="11300"
    while ! ( nc -w 2 -z "$DB_HOST" "$DB_PORT" && nc -w 2 -z "$BEANSTALK_HOST" "$BEANSTALK_DEFAULT_PORT" )
    do
        echo "Wait for db and queue"
        sleep 2
    done
}

# Process DB args and set it to global
parse_args() {
    local NON_PARSED_DB_HOST=$DB_HOST

    export DB_HOST=$(echo "$NON_PARSED_DB_HOST" | awk -F ":" '{ print $1 }')
    export DB_PORT=$(echo "$NON_PARSED_DB_HOST" | awk -F ":" '{ if (ENVIRON["DB_PORT"] != "") print ENVIRON["DB_PORT"]; else print $2 }')

    if [ -z "$DB_PORT" ]; then
        case "$DB_TYPE" in
            pgsql)
                export DB_PORT=5432
                ;;
            mysql)
                export DB_PORT=3306
                ;;
        esac
    fi
}

# Check whether PHP Censor database is already initialized
is_installed() {
    php -r '
        $dsn = sprintf("%s:host=%s;port=%s;dbname=%s", getenv("DB_TYPE"), getenv("DB_HOST"), getenv("DB_PORT"), getenv("DB_NAME"));
        try {
            $pdo = new PDO($dsn, getenv("DB_USER"), getenv("DB_PASSWORD"), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $count = (int) $pdo->query("SELECT COUNT(*) FROM project_groups")->fetchColumn();
            exit($count > 0 ? 0 : 1);
        } catch (Throwable $e) {
            exit(1);
        }
    '
}

# Entrypoint
main() {
    parse_args

    if [ ! -f ./app/config.yml ]; then
        envsubst "$ENVSUBST_VARS" < /config.tmpl.yml > ./app/config.yml
    fi

    wait_for_external_services

    if is_installed; then
        ./bin/console php-censor-migrations:migrate
    else
        ./bin/console php-censor:install --config-from-file --admin-name="$ADMIN_NAME" \
            --admin-password="$ADMIN_PASSWORD" --admin-email="$ADMIN_EMAIL"
    fi

    chown -R www-data:www-data runtime public/artifacts app/config.yml

    exec php-fpm -F
}

main
