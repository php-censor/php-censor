Plugin Hermod
=============

Triggers a deployment of the project to run via [Hermod](https://github.com/gnomii/hermod), the maintained fork of 
[Magallanes](https://github.com/andres-montanez/Magallanes) (Mage), which is archived.

Use this plugin for Hermod, and [mage3](mage3.md) for the original Magallanes: Hermod has its own command and features, 
such as `check` and `dry_run`, which Magallanes does not have.

Configuration
-------------

Hermod must be installed on the server or in your project (as `hermod` or `hermod.phar`), as it is not provided by PHP 
Censor.

### Options

* **env** [string, required] - The environment name.
* **branch** [string, optional] - The branch to deploy, instead of the one in the Hermod configuration.
* **tag** [string, optional] - The tag to deploy. It cannot be used together with `branch`.
* **check** [bool, optional] - Run `hermod check` first, and do not deploy if it finds a problem (Default: `false`).
* **dry_run** [bool, optional] - Show the commands of the deployment without running them (Default: `false`).

The step fails, without deploying anything, if `branch` or `tag` is set but empty. Quote the tags which look like 
numbers: `tag: "1.0"`.

The options common to all the plugins are supported too, for example `binary_path` if Hermod is in another directory. See 
[Configuring project](../configuring_project.md).

### Examples

Deploy the branch of the build:

```yml
deploy:
    hermod_step:
        plugin: hermod
        env: production
        branch: "%BRANCH%"
        check: true
```

With [project environments](../environments.md), deploy the environment of the build. The names must be the same in the 
Hermod configuration:

```yml
deploy:
    hermod_step:
        plugin: hermod
        env: "%ENVIRONMENT%"
        check: true
```

Do not use `%BRANCH%` in this case: it is always the default branch of the project. Hermod deploys the branch of its own 
configuration.

### Long deployments

The output of Hermod is shown in the build log when the command ends. PHP Censor stops a command which prints nothing 
for `php-censor.build.idle_timeout` seconds (600 by default, see 
[Configuring application](../configuring_application.md)): increase it if copying your files takes longer. A deployment 
stopped this way may leave the hosts locked, use `hermod deploy:unlock <environment>` to unlock them.
