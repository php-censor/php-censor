Injecting variables into messages
=================================

Precompiled variables
---------------------

Most strings used in the build configuration can have variables related to the build inserted into them with the 
following syntax:

```
"My important message is about %VARIABLE%"
```

Where `VARIABLE` can be one of the following:

* **COMMIT_ID** - The commit hash.
* **SHORT_COMMIT_ID** - The shortened version of the commit hash.
* **COMMITTER_EMAIL** - The Email address of the committer.
* **COMMIT_MESSAGE** - The message written by the committer.
* **COMMIT_LINK** - The URL to the commit.
* **BRANCH** - The name of the branch.
* **BRANCH_LINK** - The URL to the branch.
* **ENVIRONMENT** - Build environment (See [environments](environments.md)).
* **SYSTEM_VERSION** - Version of PHP Censor application.
* **PROJECT_ID** - The ID of the project.
* **BUILD_ID** - The build number.
* **PROJECT_TITLE** - The name of the project.
* **PROJECT_LINK** - The URL to the project in PHP Censor.
* **BUILD_PATH** - The path to the build.
* **BUILD_LINK** - The URL to the build in PHP Censor.


* **CURRENT_DATE** - Current date in format "Y-m-d".
* **CURRENT_TIME** - Current time in format "H-i-s".
* **CURRENT_DATETIME** - Current date and time in format "Y-m-d_H-i-s".

Environment variables
---------------------

The same build variables are also exported as environment variables for the commands run by the build
(see [shell](plugins/shell.md) and other plugins that execute commands), prefixed with `PHP_CENSOR_`:

* `PHP_CENSOR` - Always `1`, can be used to detect a build environment.
* `PHP_CENSOR_COMMIT_ID`, `PHP_CENSOR_SHORT_COMMIT_ID`, `PHP_CENSOR_COMMITTER_EMAIL`, `PHP_CENSOR_COMMIT_MESSAGE`,
  `PHP_CENSOR_COMMIT_LINK`
* `PHP_CENSOR_PROJECT_ID`, `PHP_CENSOR_PROJECT_TITLE`, `PHP_CENSOR_PROJECT_LINK`
* `PHP_CENSOR_BUILD_ID`, `PHP_CENSOR_BUILD_PATH`, `PHP_CENSOR_BUILD_LINK`
* `PHP_CENSOR_BRANCH`, `PHP_CENSOR_BRANCH_LINK`
* `PHP_CENSOR_ENVIRONMENT`, `PHP_CENSOR_SYSTEM_VERSION`

Secret variables
----------------

![See "Admin Options" -> "Secrets"](../images/menu-secrets.png "See 'Admin Options' -> 'Secrets'")

Also, you can create secret variable in admin interface (Open "Admin Options" -> "Secrets" section in admin interface: 
`://php-censor.local/secret`) and use it as variable in build configuration like:

```
"My important message is about %SECRET:secret-name%"
```

Secrets can also be created from the console with the
[`php-censor:add-secret`](commands.md) command:

```bash
./bin/console php-censor:add-secret secret-name secret-value
```

A secret name may contain only letters, numbers, `-` and `_`. Use `-f|--force` to update an existing secret.
Most plugin options that can carry sensitive data (tokens, passwords, commands, queries, messages) expand secrets.
