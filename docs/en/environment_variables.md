Environment variables
=====================

Sensitive and environment-specific values (database credentials, queue host, tokens, urls) can be kept outside of
`app/config.yml` and `app/periodical.yml`. PHP Censor reads them from environment variables, using the same approach
as the Symfony Framework:

* environment variables are loaded from `.env` files located in the PHP Censor root directory;
* any value of `app/config.yml` and `app/periodical.yml` can reference an environment variable using `%env(VAR_NAME)%`.

Environment files
-----------------

Files are loaded on every start of `bin/console` and `public/index.php` (before the configuration is parsed), using
[Symfony Dotenv](https://symfony.com/doc/current/configuration.html):

| File                  | Purpose                                                                     |
|-----------------------|-----------------------------------------------------------------------------|
| `.env`                | Default values. Should not contain real secrets.                            |
| `.env.dist`           | Template for `.env`. Used only if `.env` does not exist. Commit it to VCS.  |
| `.env.local`          | Machine-specific overrides. Never commit it. Ignored in the `test` env.     |
| `.env.$APP_ENV`       | Values for the current environment, e.g. `.env.prod`.                       |
| `.env.$APP_ENV.local` | Machine-specific overrides for the current environment. Never commit it.    |

Later files have higher priority, real environment variables have the highest priority and are never overridden by
files. A leading `export ` prefix in a file is supported.

Example of `.env`:

```bash
APP_ENV=prod
DB_HOST=db.internal
DB_PORT=5432
DB_USERNAME=php-censor
DB_PASSWORD='secret password'
QUEUE_HOST=queue.internal
```

`APP_ENV` also defines the environment of the application and defaults to `prod`. It is read before the files are
loaded, so it can only be changed in a real environment variable, not in a file. Variable `APP_DEBUG` is created
automatically from `APP_ENV` (`true` for `dev` and `test`, `false` otherwise).

If none of `.env`/`.env.dist` exists, nothing is loaded and only real environment variables are used — this is the
recommended setup for production (`php-fpm`, `Apache`, `systemd`, `Docker`).

The variables loaded from these files are not passed to the commands of the builds. To give a variable to a build, use
the [Env plugin](plugins/env.md) or a real environment variable of the worker.

Referencing variables in configuration files
--------------------------------------------

Syntax is the same as in Symfony: `%env(VAR_NAME)%`. A whole value keeps the type of the variable, so arrays and
numbers can be injected:

```yml
php-censor:
  database:
    servers:
      read:
        - host:     '%env(DB_HOST)%'
          port:     '%env(int:DB_PORT)%'
      write:
        - host:     '%env(DB_HOST)%'
          port:     '%env(int:DB_PORT)%'
    type:     '%env(DB_TYPE)%'
    name:     '%env(DB_NAME)%'
    username: '%env(DB_USERNAME)%'
    password: '%env(DB_PASSWORD)%'
  url: '%env(APP_URL)%'
  queue:
    host:     '%env(QUEUE_HOST)%'
    port:     '%env(int:QUEUE_PORT)%'
    name:     '%env(QUEUE_NAME)%'
    lifetime: '%env(int:QUEUE_LIFETIME)%'
  email_settings:
    from_address: 'PHP Censor <no-reply@php-censor.local>'
    smtp_password: '%env(default::SMTP_PASSWORD)%' # null if SMTP_PASSWORD is not set
```

Supported prefixes (processed by the standard Symfony `EnvVarProcessor`):

| Prefix               | Result                                                    |
|----------------------|-----------------------------------------------------------|
| `int:`               | Integer cast                                              |
| `bool:`              | `true` for `1`, `true`, `on`, `yes`                       |
| `float:`             | Float cast                                                |
| `string:`            | String cast                                               |
| `json:`              | Result of `json_decode()`                                 |
| `csv:`               | Result of `str_getcsv()`                                  |
| `base64:`            | Result of `base64_decode()` — for binary or multiline data |
| `trim:`              | Trimmed value (prefixes can be combined: `base64:trim:`)  |
| `url:`               | Result of `urldecode()`                                   |
| `const:`             | Value of a PHP constant                                   |
| `not:`               | Negated boolean value                                     |
| `defined:`           | `true` if the variable is set, `false` otherwise          |
| `default:`           | `null` if the variable is not set (see below)             |
| `default:VALUE:`     | `VALUE` literal if the variable is not set (see below)    |
| `require:`           | Loads a PHP file and returns its value                    |
| `file:`              | Contents of a file (also `file:base64:`)                  |
| `key:SUBKEY:`        | Value of a key from a JSON map variable                   |
| `enum:`              | Enum case of a backed enum: `%env(enum:App\Priority:VAR)%` — value of `VAR` passed to `from()` |

If a placeholder occupies the whole value, the resolved type is preserved (`bool:`, `int:`, `json:` return
`true`/`5`/an array). If it is a part of a string, the value is converted to string — this allows compositions like
`'%env(DB_TYPE)%://...'`, but an array variable cannot be used inside a string.

Fallback value

Unlike Symfony, where `default:` expects a container parameter name, PHP Censor uses the literal after `default:` as
the fallback value:

```yml
  url: '%env(default:http://localhost:8080:APP_URL)%' # 'http://localhost:8080' if APP_URL is not set
  smtp_password: '%env(default::SMTP_PASSWORD)%'      # null if SMTP_PASSWORD is not set
  per_page: '%env(int:default:10:PER_PAGE)%'          # 10 if PER_PAGE is not set
```

Missing variables and invalid prefixes raise a configuration error which mentions the configuration file and the
variable name. Errors in `app/periodical.yml` are logged and do not stop a worker.

A placeholder can be nested into another one — the inner one resolves first and its value is used as the variable
name:

```yml
  token: '%env(%env(TOKEN_ENV_NAME)%)%' # if TOKEN_ENV_NAME=API_TOKEN, the value of API_TOKEN is used
```

Periodical builds

`app/periodical.yml` supports the same syntax:

```yml
- project_id: 1
  branch:     main
  cron_expr:  '0 3 * * *'
  env:        '%env(json:PERIODICAL_ENV)%'
```

Providing variables on production
---------------------------------

Recommended way — real environment variables, no `.env` files:

* `php-fpm` — pool configuration (`clear_env` must be `no`, otherwise the environment is not passed to PHP):

  ```ini
  clear_env = no
  env[DB_HOST]=db.internal
  env[DB_PASSWORD]=secret
  ```

  or via `docker`/`systemd` environment of the `php-fpm` service.

* `systemd` unit:

  ```ini
  [Service]
  EnvironmentFile=/etc/php-censor/php-censor.env
  ExecStart=/usr/bin/php /var/www/php-censor/bin/console php-censor:worker
  ```

* `Apache` — `SetEnv`/`PassEnv` (`mod_env`) or `SetEnvIf`. Note that variables set this way are visible in
  `$_SERVER` only, which is supported.
* `nginx + fastcgi` — `fastcgi_param DB_HOST "db.internal";` in the server/location block.
* `Docker` / `docker-compose` — `environment:` or `env_file:`.

If variables are provided in a file, keep `.env` (without secrets) plus `.env.local` (with secrets, mode `0600`,
outside of the web root or protected by the web-server rules). `.env*` files are ignored by git, only `.env.dist`
is committed.

Limitations
-----------

* Variables are resolved when `app/config.yml` and `app/periodical.yml` are parsed. Values already exported to
  `$_ENV`/`$_SERVER` are not re-resolved.
* Build project configs (`.php-censor.yml`) are **not** processed — they support their own `%SECRET:VAR%` syntax.
* There is no escaping mechanism: a literal `%env(...)%` sequence cannot be written as a value.
* `file:` and `require:` prefixes read files from the file system accessible by the PHP process.
