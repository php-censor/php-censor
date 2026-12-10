Changelog 3.0
=============

The format is based on [Keep a Changelog](http://keepachangelog.com/en/1.0.0/) and this project adheres to
[Semantic Versioning](http://semver.org/spec/v2.0.0.html).


## Unreleased

### Added

- **[Security]** OpenID Connect authentication provider (`type: openid`): Authorization Code flow with PKCE, automatic user creation, access filters (groups, email domains), administrator synchronisation from groups, optional linking of existing accounts. See [configuring the application](/docs/en/configuring_application.md#openid-connect). **Upgrading requires running the database migrations** (`./bin/console php-censor-migrations:migrate`): they create the new `user_identities` table. Warning: providers that do not send `email_verified` (e.g. Microsoft Entra ID) need `trust_email: true`; combining it with `link_existing_users: true` on a multi-tenant IdP enables account takeover ("nOAuth"), so only use it with a single-tenant IdP where users cannot change their email.
- **[Security]** A misconfigured OpenID Connect entry in `auth_providers` is skipped and logged (PHP error log) instead of breaking the login page; any other broken entry (`internal`, `ldap`, unknown type...) still fails loudly.
- **[UI]** The user list shows administrators how each account signs in (provider, or the label of its OpenID Connect provider) and the date of its last single sign-on.
- **[Security]** While an OpenID Connect provider is configured, non-admin users can no longer change their own email from their profile (administrators still can, from the user list).


## [3.0.0](https://github.com/php-censor/php-censor/tree/3.0.0) (2025-03-30)

[Full Changelog](https://github.com/php-censor/php-censor/compare/2.1.6...3.0.0)

### [How tp upgrade from v2 to v3](/docs/en/upgrades/UPGRADE_3.0.md)

### Added

- Regenerate or remove the SSH key of a project from its edit form ("SSH key" choice), with a confirmation.
- SHA256 fingerprint and copy button for the project public key.
- `%PROJECT_TITLE%` and `%HOSTNAME%` variables in the `php-censor.ssh.comment` option, to tell the deploy keys of
  projects and of PHP Censor instances apart. The default comment is now `%PROJECT_TITLE%@php-censor` (was
  `admin@php-censor`).
- CLI commands for secrets.
- PHP executable path in `build_settings` config.
- **[TelegramNotify]** Notifications in telegram group topics. Pull request [#440](https://github.com/php-censor/php-censor/pull/440). Thanks to [@yugeon](https://github.com/yugeon).

### Changed

- **Minimal PHP version increased to 8.4 (from 7.4)**.
- **Generated SSH deploy keys are Ed25519 by default (were RSA).** New `php-censor.ssh.type` option (`ed25519` or
  `rsa`, for old servers); `php-censor.ssh.strength` now only applies to RSA keys, and its default is 3072 (was
  2048). See the upgrade guide.
- The private key of a project is never sent to the browser: the add form generates the key pair on save ("SSH key"
  choice, generate by default) instead of pre-filling a generated private key, and a blank private key field of the
  edit form keeps the current key. The public key is derived from the private key on the server.

### Fixed

- SSH key generation left the generated key pair in the temporary directory, and failed silently.
- The SSH key file of a build was not removed when the clone threw an exception.
- The git/svn ssh wrapper split arguments containing spaces (`$*` instead of `"$@"`), and the git, svn and Mercurial
  clones did not quote the key file path.
- A private key pasted without a trailing newline or with CRLF line endings was rejected by ssh.
- The project public key was displayed without HTML escaping, and still displayed after its private key was removed.

### Removed

- **[HipchatNotify]** HipChat notification plugin (It was shut down in 2019). Pull request [#433](https://github.com/php-censor/php-censor/pull/433). Thanks to [@StudioMaX](https://github.com/StudioMaX).
- **[FlowdockNotify]** Flowdock notification plugin (It was shut down in 2022).


## Other versions

- [0.x Changelog](/docs/en/changelogs/CHANGELOG_0.x.md)
- [1.0 Changelog](/docs/en/changelogs/CHANGELOG_1.0.md)
- [1.1 Changelog](/docs/en/changelogs/CHANGELOG_1.1.md)
- [1.2 Changelog](/docs/en/changelogs/CHANGELOG_1.2.md)
- [1.3 Changelog](/docs/en/changelogs/CHANGELOG_1.3.md)
- [2.0 Changelog](/docs/en/changelogs/CHANGELOG_2.0.md)
- [2.1 Changelog](/docs/en/changelogs/CHANGELOG_2.1.md)
