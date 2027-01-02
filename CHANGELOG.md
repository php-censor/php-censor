Changelog 3.0
=============

The format is based on [Keep a Changelog](http://keepachangelog.com/en/1.0.0/) and this project adheres to
[Semantic Versioning](http://semver.org/spec/v2.0.0.html).


## [3.0.0](https://github.com/php-censor/php-censor/tree/3.0.0) (2025-03-30)

[Full Changelog](https://github.com/php-censor/php-censor/compare/2.1.6...3.0.0)

### [How tp upgrade from v2 to v3](/docs/en/upgrades/UPGRADE_3.0.md)

### Added

- CLI commands for management secrets.
- PHP executable path in `build_settings` config.
- `.yaml` extension support for the in-repository project config (`.php-censor.yaml`). If both files exist,
  `.php-censor.yaml` takes precedence. **A `.php-censor.yaml` file that was ignored until now becomes the build config**.
- OpenID Connect authentication provider (`type: openid`). See: [documentaion](docs/en/configuring_application.md). Pull request [#454](https://github.com/php-censor/php-censor/pull/454). Thanks to [@gnomii](https://github.com/gnomii).
- "Disable parallel builds" project option: with several workers, the builds of the project run one at a time, in their
  creation order, so a slow build cannot deploy an old version over a newer one. Pull request [#487](https://github.com/php-censor/php-censor/pull/487). Thanks to [@gnomii](https://github.com/gnomii).
- **[Hermod]** Deployment plugin for [Hermod](https://github.com/gnomii/hermod), the maintained fork of Magallanes (Mage). See: [documentation](docs/en/plugins/hermod.md).

### Changed

- **Minimal PHP version increased to 8.4 (from 7.4)**.
- Reworked SSH key management in the project (added editing, deletion, etc.). Generated SSH deploy keys (option `php-censor.ssh.type`) are Ed25519 by default (were RSA). Pull request [#451](https://github.com/php-censor/php-censor/pull/451). Thanks to [@gnomii](https://github.com/gnomii).
- **[TelegramNotify]** Notifications in telegram group topics. Pull request [#440](https://github.com/php-censor/php-censor/pull/440). Thanks to [@yugeon](https://github.com/yugeon).

### Fixed

- CSRF: a form was accepted without a token when no token had been issued in the session, and the profile form did
  not check its token at all. Tokens are now compared in constant time.
- Session fixation: the session id was kept when logging in (form, "remember me" cookie, password reset) and when
  logging out. It is now regenerated.
- An empty (or non-array) in-repository project config produced a successful build without running any plugin. The
  default config is now used, with a warning in the build log.
- Saving the user edit form reset the user's language and "items per page" preferences to the defaults.
- PHP 8.6 deprecation in `Model`: `is_a()` called with a string.
- **[Mage3]** The Mage log was never shown in the build log, because of a type error.
- **[Mage3]** An absolute `log_dir` was resolved from the build directory. **A `log_dir` starting with `/` is now an
  absolute path**: remove the leading `/` if it is relative to the build directory.
- Option injection in the version control commands run by the worker: a branch, a tag or a commit ID that starts
  with "-" was read as an option (for Mercurial, `--config=alias.clone=!<command>` replaced the clone command with
  a shell command; for a local project with a bare repository, `git archive --output=<path>` emptied an arbitrary
  file). The branch is now passed to `hg` as the value of `--rev=`, `git archive` is called with
  `--end-of-options` (Git 2.24 or newer), and such values are rejected when a build is created.
- The variables of PHP Censor's own `.env` files (database password included) were passed to the commands of the
  builds. With them, a Symfony project ignored the `APP_ENV` set in a command (`APP_ENV=prod composer install --no-dev`)
  and used the one of its `.env` file. **A build that relied on these variables must now define them itself**.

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
