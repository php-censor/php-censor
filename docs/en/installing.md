Installing
==========

Requirements
------------

* PHP **8.4** or newer (CLI and web SAPI).
* PHP extensions: `PDO` (with the `pdo_mysql` or `pdo_pgsql` driver for your database), `openssl`, `json`, `curl`,
  `dom`, `libxml`, `SimpleXML` and `bcmath`.
* The `exec`, `shell_exec` and `proc_open` functions must not be disabled in `php.ini` (the installer checks this).
* A database: MySQL/MariaDB or PostgreSQL.
* Beanstalkd and a process manager (Systemd or Supervisord) if you are going to use the [worker](workers/worker.md).

* Go to the directory in which you want to install PHP Censor, for example: `/var/www`:

```bash
cd /var/www
```

* Create project by Composer:

```bash
composer create-project \
    php-censor/php-censor \
    php-censor.local \
    --keep-vcs
```

Or download [latest archive](https://github.com/php-censor/php-censor/releases/latest) from GitHub, unzip it and run
`composer install`.

* Create an empty database for your application (MySQL/MariaDB or PostgreSQL);

* Install Beanstalkd Queue (Optional, if you are going to use a queue with Worker):

```bash
# For Debian-based
aptitude install beanstalkd
# Check if the service is running:
/etc/init.d/beanstalkd status
# If it's not running, start it:
/etc/init.d/beanstalkd start
```

* Install PHP Censor itself:

```bash
cd ./php-censor.local

# Interactive installation
./bin/console php-censor:install

# Non-interactive installation
./bin/console php-censor:install \
    --url='http://php-censor.local' \
    --db-type=pgsql \
    --db-host=localhost \
    --db-pgsql-sslmode=prefer \
    --db-name=php-censor \
    --db-user=php-censor \
    --db-password=php-censor \
    --db-port=default \ # Value 'default': 5432 for PostgreSQL and 3306 for MySQL
    --admin-name=admin \
    --admin-password=admin \
    --admin-email='admin@php-censor.local' \
    --queue-host=localhost \
    --queue-port=11300 \
    --queue-name=php-censor \
    --php='php8.4'

# Non-interactive installation with prepared config.yml file
./bin/console php-censor:install \
    --config-from-file=yes \
    --admin-name=admin \
    --admin-password=admin \
    --admin-email='admin@php-censor.local'
```

* [Add a virtual host to your web server](virtual_host.md), pointing to the `public` directory within your new
  PHP Censor directory. You'll need to set up rewrite rules to point all non-existent requests to PHP Censor;

* [Set up the PHP Censor Worker](workers/worker.md);

## Installing via Docker

PHP Censor provides Docker images and docker-compose files in the [`docker/`](https://github.com/php-censor/php-censor/tree/master/docker) directory. You can use them to run the entire stack (database, queue, web interface, and worker) with a single command.

### Requirements

* Docker Engine v20.10+
* Docker Compose v2.0+

### Quick start

Default way with PostgreSQL database:

```bash
docker compose -f docker/docker-compose.postgres.yml up -d --build
```

Or if you want to use it with MySQL:

```bash
docker compose -f docker/docker-compose.mysql.yml up -d --build
```

The web interface will be available at `http://localhost:8080`.

### Configuration

PHP Censor uses environment variables to configure the application. The docker-compose files use the following variables:

**Database:**

* `DB_HOST` (default: `db`)
* `DB_PORT` (default: `5432` for PostgreSQL, `3306` for MySQL)
* `DB_NAME` (default: `php_censor`)
* `DB_USER` (default: `php_censor`)
* `DB_PASSWORD` (default: `changePassword`)
* `DB_TYPE` (`pgsql` or `mysql`)

**Queue:**

* `QUEUE_HOST` (default: `queue`)
* `QUEUE_PORT` (default: `11300`)
* `QUEUE_NAME` (default: `php_censor`)
* `QUEUE_LIFETIME` (default: `600`)

**Application:**

* `APP_URL` (default: `http://php-censor.test`)

**Admin user (web container only):**

* `ADMIN_NAME` (default: `admin`)
* `ADMIN_EMAIL` (default: `admin@php-censor.test`)
* `ADMIN_PASSWORD` (default: `admin`)

**Optional:**

* `SMTP_HOST`, `SMTP_PORT`, `SMTP_USER`, `SMTP_PASSWORD`, `SMTP_FROM`, `SMTP_DEFAULT_TO`, `SMTP_ENCRYPT`
* `GITHUB_TOKEN`

You can override these variables in two ways:

1. **Using a `.env` file** in the project root:

```bash
DB_NAME=my_php_censor
DB_USER=myuser
DB_PASSWORD=mypassword
APP_URL=https://censor.example.com
```

2. **Editing docker-compose files directly** in the `environment:` section of the `web` and `worker` services.

### Scaling workers

To run multiple workers, use the `--scale` option:

```bash
docker compose -f docker/docker-compose.postgres.yml up -d --scale worker=4
```

### Installing custom dependencies

You can install additional PHP extensions or Composer dependencies (e.g., plugins) when the worker starts. Mount your installation script to `/docker-init.d/install.sh`:

```bash
docker compose -f docker/docker-compose.postgres.yml up -d \
  -v $PWD/my_install.sh:/docker-init.d/install.sh
```

Example `my_install.sh`:

```bash
#!/bin/sh
docker-php-ext-install -j$(nproc) gd
composer require php-censor/php-censor-deployer-plugin:^1.0
```

### Data persistence

Database data is stored in Docker volumes (`postgres_data` or `mysql_data`). To reset the database, use:

```bash
docker compose -f docker/docker-compose.postgres.yml down -v
```

Build artifacts are stored in the `docker/artifacts/` directory (mounted as a volume).

For more details on environment variables and configuration, see [Environment variables](environment_variables.md).
