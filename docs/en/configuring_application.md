Configuring PHP Censor
======================

The PHP Censor configuration on the server is automatically generated into the `config.yml` file during installation.
One might need to also edit the file manually.

There is `config.yml` example:

```yml
php-censor:
  database:
    servers:
      read:
        - host:          localhost
          port:          3306
          pgsql-sslmode: prefer # disable, allow, prefer, require, verify-ca, or verify-full. See https://www.postgresql.org/docs/8.4/libpq-connect.html#LIBPQ-CONNECT-SSLMODE for details
      write:
        - host:          localhost
          port:          3306
          pgsql-sslmode: prefer
    type:     mysql # Database type: "mysql" or "pgsql"
    name:     php-censor-db
    username: php-censor-user
    password: php-censor-password
  php:      php # Default PHP executable path for builds (for example: 'php8.4' or '/usr/local/bin/php'; default: 'php')
  language: en
  per_page: 10
  url:      'http://php-censor.local'
  realtime_ui: true # If true dashboard and ui are periodically updated using ajax
  webhook:
    log_requests: false
  email_settings:
    from_address:    'PHP Censor <no-reply@php-censor.local>'
    smtp_address:    null
    smtp_port:       null
    smtp_username:   null
    smtp_password:   null
    smtp_encryption: null # null (plain SMTP) | 'tls' (mandatory STARTTLS, usually port 587) | 'ssl' (implicit TLS, usually port 465)
  queue:
    host:     localhost
    port:     11300
    name:     php-censor-queue
    lifetime: 600
  log:
    rotate:    true
    max_files: 10
  ssh:
    type: ed25519                   # SSH keys type: ed25519 or rsa (default: ed25519, use rsa for old servers)
    strength: 4096                  # RSA keys strength, ignored for ed25519 (default: 3072)
    comment: '%PROJECT_TITLE%@%HOSTNAME%' # SSH keys comment, with the variables %PROJECT_TITLE% (spaces become "-") and %HOSTNAME% (host generating the key) (default: %PROJECT_TITLE%@php-censor)
  bitbucket:
    username: xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
    app_password: 'xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx'
    comments:
      commit:       false # This option allow/deny to post comments to Bitbucket commit
      pull_request: false # This option allow/deny to post comments to Bitbucket Pull Request
    status:
      commit: false # This option allow/deny to post status to Bitbucket commit
  github:
    token: 'xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx'
    per_page: 30 # Optional. Number of commits fetched per request when a pull request webhook is processed (GitHub API "per_page" parameter). Not set by default (GitHub API default is used).
    comments:
      commit:       false # This option allow/deny to post comments to Github commit
      pull_request: false # This option allow/deny to post comments to Github Pull Request
    status:
      commit: false # This option allow/deny to post status to Github commit
  build:
    remove_builds:          true  # This option allow/deny build cleaning
    writer_buffer_size:     500   # BuildErrorWriter buffer size (count of inserts in one SQL query)
    allow_public_artifacts: false # This option allow/deny to generate public artifacts (PHPUnit code coverage html report, Pdepend html reports)
    keep_builds:            100   # How much builds is keeping when cleaning old builds.
    timeout:                86400 # Maximum duration of one build command, in seconds (default: 86400)
    idle_timeout:           600   # Maximum time one build command can run without any output, in seconds (default: 600)
  security:
    disable_auth:    false # This option allows/deny you to disable authentication for PHP Censor
    default_user_id: 1     # Default user when authentication disabled
    login_throttle:
      max_attempts: 5      # Failed logins allowed for the same login and client IP within the window (default: 5)
      window:       900    # Window in seconds (default: 900)
    auth_providers:        # Authentication providers
      internal:
        type: internal # Default provider (PHP Censor internal authentication)
      ldap:
        type: ldap # Your LDAP provider
        data:
          host:           'ldap.php-censor.local'
          port:           389
          base_dn:        'dc=php-censor,dc=local'
          mail_attribute: mail
      authentik:
        type: openid # OpenID Connect provider (see "OpenID Connect" below)
        label: 'Authentik'
        issuer: 'https://auth.example.com/application/o/php-censor/'
        client_id: 'php-censor'
        client_secret: 'xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx'
        allowed_groups: ['php-censor-users']
        admin_groups: ['php-censor-admins']
  dashboard_widgets:
    all_projects:
      side: left
    last_builds:
      side: right
  ```

Environment variables
---------------------

Sensitive and environment-specific values can be injected directly into `config.yml` using the `%env(VAR)%` syntax
(see [Environment variables](environment_variables.md)).

PHP executable for builds
-------------------------

The `php-censor.php` option sets the default PHP CLI executable path used to run plugins during builds (default: `php`).
Use it when builds should run with a specific PHP binary by default instead of `php` from `PATH`:

```yml
php-censor:
  php: php8.4 # or '/usr/local/bin/php'
```

Individual projects can override this setting using the `build_settings.php` option in their
[build configuration](configuring_project.md#common-build-settings) (`.php-censor.yml` or project build configuration in
the web interface).

Login throttling
----------------

After `php-censor.security.login_throttle.max_attempts` failed logins (default: `5`) for the same login and client IP
within `php-censor.security.login_throttle.window` seconds (default: `900`), further attempts are refused without
checking the password and are shown as a failed login. A successful login resets the counter. Other accounts and other
client IPs are not affected. The counters are kept in `runtime/cache`.

```yml
php-censor:
  security:
    login_throttle:
      max_attempts: 5
      window:       900
```

Dashboard widgets
-----------------

* `all_projects` - all projects build status
* `last_builds` - last builds
* `build_errors` - not successful builds

Each widget can be located in the left or right column, use the `side` option for this:

```yml
    all_projects:
      side: left
```


OpenID Connect
--------------

The `openid` authentication provider lets users sign in with any OpenID Connect identity provider (IdP: Authentik,
Keycloak, Azure AD / Entra ID, Google...) using the Authorization Code flow with PKCE, `state` and `nonce`.
Users are created automatically on their first successful login.

**Upgrading:** this feature adds a `user_identities` table. On an existing installation, apply the database
migrations (`./bin/console php-censor-migrations:migrate`, see [updating](updating.md)) before enabling an `openid`
provider.

The options are written directly under the provider entry (not under a `data` key, unlike `ldap`):

```yml
  security:
    auth_providers:
      internal:
        type: internal
      authentik:                 # Provider key, see below
        type: openid
        label: 'Authentik'
        issuer: 'https://auth.example.com/application/o/php-censor/'
        client_id: 'php-censor'
        client_secret: 'xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx'
        scopes: ['openid', 'email', 'profile']
        groups_claim: groups
        allowed_groups: ['php-censor-users']
        admin_groups: ['php-censor-admins']
```

### Options

| Option                | Default                       | Description |
|-----------------------|-------------------------------|-------------|
| `type`                | -                             | Must be `openid`. |
| `label`               | the provider key              | Provider name shown in `Sign in with <label>` and in error messages. |
| `issuer`              | - (required)                  | Issuer URL. Must use `https` (`http` is accepted only for `localhost` and `127.0.0.1`). It is compared byte-for-byte with the issuer announced by the discovery document (`<issuer>/.well-known/openid-configuration`): copy it exactly, including a trailing slash (Authentik issuers end with a slash). |
| `client_id`           | - (required)                  | Client ID of the application registered at the IdP. |
| `client_secret`       | - (required)                  | Client secret (confidential client). |
| `scopes`              | `['openid', 'email', 'profile']` | Scopes requested from the IdP. |
| `groups_claim`        | `groups`                      | Name of the claim that contains the user's groups (a list of strings, or a single string). |
| `allowed_groups`      | `[]`                          | The user must belong to at least one of these groups. |
| `allowed_domains`     | `[]`                          | The email domain of the user must be one of these (case-insensitive). Requires a verified email. |
| `allow_any_user`      | `false`                       | Allow every user authenticated by the IdP. |
| `admin_groups`        | `[]`                          | Members of these groups are administrators in PHP Censor. |
| `link_existing_users` | `false`                       | Link the IdP identity to an existing local account with the same email (see below). |
| `trust_email`         | `false`                       | Consider the email as verified even if the IdP does not send `email_verified: true` (see below). |

The provider key (`authentik` above) must match `^[a-z][a-z0-9_-]*$`; `internal` is reserved.

> **Warning:** never reuse for an `openid` entry a provider key that was previously used by another provider type
> (for example an old `ldap` entry). Existing accounts still carrying that key would be treated as accounts of the
> OpenID Connect provider. Pick a new key.

When both `allowed_groups` and `allowed_domains` are set, the user must satisfy both.

### Redirect URI

Register this redirect URI (callback URL) at the IdP:

```
<APP_URL>session/openid-callback/<provider_key>
```

for example `https://php-censor.example.com/session/openid-callback/authentik`. `APP_URL` is the application URL
configured for PHP Censor (it ends with a slash). The login button points to `session/openid-login/<provider_key>`.

### Access filter is mandatory

At least one access filter must be configured: `allowed_groups`, `allowed_domains` or `allow_any_user: true`.
Without a filter, anybody with an account at the IdP could sign in, so the provider is disabled (the reason is
logged) and the rest of the login page keeps working. Options must have the right types (lists of strings,
booleans); a misconfigured `openid` entry is skipped and the error is logged in the same way. Any other broken entry
(`internal`, `ldap`, missing or unknown `type`) still stops the application with an error, as before.

### Claims, email and groups

* The user's email is mandatory and must be a valid address (`FILTER_VALIDATE_EMAIL`; internationalised addresses
  may be rejected).
* `email_verified` must be the boolean `true`, unless `trust_email: true`. An unverified email is refused when
  `allowed_domains` is used, when a user would be created, and when an account would be linked.
* The ID token is used first. The `userinfo` endpoint is called only when the ID token has no email, or has no
  groups claim while `allowed_groups` or `admin_groups` is configured. If groups are needed and neither the ID token
  nor the `userinfo` response (or no `userinfo` endpoint at all) provides the groups claim, the login fails: users
  are never silently demoted or filtered on missing data. A groups claim that is neither a string nor a list of
  strings only (for example a list of objects) counts as missing.
* The name of a new account is taken from `preferred_username`, then `name`, then the local part of the email.
  If this name is already used by another account, the email address is used as name.

`trust_email: true` is only safe when users cannot change their email address at the IdP (or when the IdP does not
verify emails but is a closed, administrated directory). Never enable it for a public IdP.

> **Warning:** some providers never send `email_verified` (for example Microsoft Entra ID / Azure AD), so they need
> `trust_email: true`. Combining `trust_email: true` with `link_existing_users: true` on a **multi-tenant** IdP
> enables account takeover ("nOAuth"): anybody able to set an arbitrary email address in their own tenant could be
> linked to an existing PHP Censor account. Only use this combination with a single-tenant IdP where users cannot
> change their email address.

### Administrators

With `admin_groups`, the administrator flag is synchronised at each login: users in one of these groups become
administrators, others lose the flag. This applies to every account created through OpenID Connect (including one created
under a provider key that has since been renamed), never to a local account (`internal` or another password-based
provider) linked with `link_existing_users`. Without `admin_groups`, the flag is never changed by the provider.

### Linking existing accounts

By default (`link_existing_users: false`), a user whose email matches an existing PHP Censor account is refused:
the IdP identity is never bound to an account it did not create. This does not prove that the local account belongs
to that person, it only keeps them apart (an account holding somebody else's email blocks that person's first SSO
sign-in until an administrator fixes or deletes it). With `link_existing_users: true`, the IdP identity is linked to
the existing account with the same email, when all these conditions are met:

* the email is verified (see above);
* the account is not an administrator;
* the account uses the `internal` provider or a password-based provider (not another `openid` provider, nor this one);
* only one account matches the email (the comparison ignores case; several matches are refused).

Once linked, the user signs in through the IdP and the account keeps its provider.

`link_existing_users` trusts the email stored on local accounts: whoever owns the local account matching the IdP
email gets the IdP identity. Before enabling it, an administrator must make sure that the emails of the local
accounts are correct and belong to their owners.

While at least one OpenID Connect provider is configured (even one disabled for a bad configuration), non-admin users cannot change their own email address in their
profile (so that nobody can claim another person's email before their first SSO sign-in); administrators still
change emails from the user list.

### Accounts created by OpenID Connect

These accounts have no usable password: they cannot use password login, the forgot/reset password pages, nor
change their email or password in their profile.

### Limitations

* There is no ban: deleting a user in PHP Censor does not prevent them from signing in again, since the account is
  created again at the next login. Restrict access at the IdP or with the access filters.
* A PHP Censor session stays valid until it expires, even if the user is deactivated at the IdP.
* Logout is local only: the user is not logged out from the IdP.
* There is one pending login per provider and per browser session: opening the login in two tabs at once makes
  the callback of the first tab fail (just sign in again).

### Example: Authentik

1. In Authentik, create an application with an *OAuth2/OpenID Provider*. Use a *confidential* client type and
   note the client ID and secret.
2. Add the redirect URI `https://php-censor.example.com/session/openid-callback/authentik` (strict matching).
3. Select the scopes `openid`, `email` and `profile`, and make sure the groups claim is included in the issued
   tokens (a scope mapping that exposes `groups`; the default profile mapping of Authentik may already provide it,
   check your version). Without it, `allowed_groups` and `admin_groups` cannot work.
4. Assign the application to the users or groups that may use it.
5. Copy the issuer shown by the provider (for example `https://auth.example.com/application/o/php-censor/`),
   including the trailing slash, in the `issuer` option:

```yml
  security:
    auth_providers:
      internal:
        type: internal
      authentik:
        type: openid
        label: 'Authentik'
        issuer: 'https://auth.example.com/application/o/php-censor/'
        client_id: 'php-censor'
        client_secret: 'xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx'
        allowed_groups: ['php-censor-users']
        admin_groups: ['php-censor-admins']
```
