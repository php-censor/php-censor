PHP Censor Documentation
========================

Getting Started
---------------

* [Installing PHP Censor](installing.md)
    * [Installing via Docker](installing.md#installing-via-docker)
    * [Adding a virtual host](virtual_host.md)
    * [Run builds using a worker](workers/worker.md)
* [Adding PHP Censor support to your projects](configuring_project.md)
* [Updating PHP Censor](updating.md)
* [Configuring PHP Censor](configuring_application.md)
* [Environment variables](environment_variables.md)

Using PHP Censor
----------------

* Automatically building commits pushed to
    * [Git](sources/git.md)
    * [Github (Git)](sources/github.md)
    * [Bitbucket (Git)](sources/bitbucket.md)
    * [GitLab (Git)](sources/gitlab.md)
    * [Gogs (Git)](sources/gogs.md)
    * [Mercurial/Hg](sources/hg.md)
    * [Bitbucket (Hg)](sources/bitbucket.md)
    * [Subversion/Svn](sources/svn.md)
* [Injecting variables into messages](interpolation.md)
* [Project Status Images and Status Page](status.md)
* [Build environments](environments.md)
* [Periodical builds](periodical_builds.md)
* [Console commands](commands.md)
* [CCMenu/CCTray integration](ccmenu.md)

Plugins
-------

### Dependencies

* [Composer](plugins/composer.md) - `composer`
* [Security Checker](plugins/security_checker.md) - SensioLabs Security Checker Plugin (`security_checker`).

### Tests

* [Atoum](plugins/atoum.md) - `atoum`
* [Behat](plugins/behat.md) - `behat`
* [Codeception](plugins/codeception.md) - `codeception`
* [PHP Unit](plugins/php_unit.md) - `php_unit`
* [PHP Spec](plugins/php_spec.md) - `php_spec`

### Code Style

* [Lint](plugins/lint.md) - `lint`
* [PDepend](plugins/pdepend.md) - `pdepend`
* [Phan](plugins/phan.md) - `phan`
* [Psalm](plugins/psalm.md) - `psalm`
* [PHPStan](plugins/php_stan.md) - `php_stan`
* [Pahout](plugins/pahout.md) - `pahout`
* [Phlint](plugins/phlint.md) - `phlint`
* [PHP Code Sniffer](plugins/php_code_sniffer.md) - `php_code_sniffer`
* [PHP Copy/Paste Detector](plugins/php_cpd.md) - `php_cpd`
* [PHP Coding Standards Fixer](plugins/php_cs_fixer.md) - `php_cs_fixer`
* [PHP Docblock Checker](plugins/php_docblock_checker.md) - `php_docblock_checker`
* [PHP Loc](plugins/php_loc.md) - `php_loc`
* [PHP Mess Detector](plugins/php_mess_detector.md) - `php_mess_detector`
* [PHP Parallel Lint](plugins/php_parallel_lint.md) - `php_parallel_lint`
* [PHP Tal Lint](plugins/php_tal_lint.md) - `php_tal_lint`
* [Technical Debt](plugins/technical_debt.md) - `technical_debt`
* [SensioLabs Insight](plugins/sensiolabs_insight.md) - `sensiolabs_insight`

### Databases

* [MySQL](plugins/mysql.md) - `mysql`
* [PostgreSQL](plugins/pgsql.md) - `pgsql`
* [SQLite](plugins/sqlite.md) - `sqlite`

### Deployment

* [Mage](plugins/mage.md) - `mage`
* [Mage v3](plugins/mage3.md) - `mage3`
* [Hermod](plugins/hermod.md) - `hermod`
* [Phing](plugins/phing.md) - `phing`
* [Deployer](plugins/deployer.md) - `deployer`
* [DeployerOrg](plugins/deployer_org.md) - `deployer_org`

### Notifications

* [Bitbucket](plugins/bitbucket_notify.md) - `bitbucket_notify`
* [Campfire](plugins/campfire_notify.md) - `campfire_notify`
* [Email](plugins/email_notify.md) - `email_notify`
* [IRC](plugins/irc_notify.md) - `irc_notify`
* [Slack](plugins/slack_notify.md) - `slack_notify`
* [Telegram](plugins/telegram_notify.md) - `telegram_notify`
* [Webhook](plugins/webhook_notify.md) - `webhook_notify`
* [XMPP](plugins/xmpp_notify.md) - `xmpp_notify`

### Other

* [Clean Build](plugins/clean_build.md) - `clean_build`
* [Copy Build](plugins/copy_build.md) - `copy_build`
* [Env](plugins/env.md) - `env`
* [Git](plugins/git.md) - `git`
* [Grunt](plugins/grunt.md) - `grunt`
* [Gulp](plugins/gulp.md) - `gulp`
* [Package Build](plugins/package_build.md) - `package_build`
* [Phar](plugins/phar.md) - `phar`
* [Shell](plugins/shell.md) - `shell`
* [Wipe](plugins/wipe.md) - `wipe`
