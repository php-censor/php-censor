Console commands
================

* `php-censor:create-admin` - Create an admin user.
* `php-censor:create-build` - Create a build for a project.
* `php-censor:periodical-builds` - Create [periodical builds](periodical_builds.md) and add them to the queue.
* `php-censor:remove-old-builds` - Clean up old builds.
* `php-censor:install` - Install PHP Censor.
* `php-censor:rebuild-queue` - Rebuilds the PHP Censor worker queue.
* `php-censor:worker` - Runs the PHP Censor build worker.
* `php-censor:add-secret` - Create or update a [secret variable](interpolation.md#secret-variables) (arguments:
  `secret-name`, `secret-value`; option `-f|--force` updates an existing secret).

Database migrations
-------------------

The following [Phinx](https://phinx.org/) commands are available (see [updating](updating.md)):

* `php-censor-migrations:create` - Create a new migration.
* `php-censor-migrations:migrate` - Apply pending migrations.
* `php-censor-migrations:rollback` - Roll back the last migration.
* `php-censor-migrations:status` - Show migration status.
