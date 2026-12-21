Plugin Shell
============

Runs a given Shell command.

Configuration
-------------

### Options

* **commands** [array, required] - The shell commands to run.
* **execute_all** [bool, optional, default: false] - If is true all commands will be execute if one of the commands 
failed.

```yml
setup:
   shell_step:
       plugin: shell
       execute_all: true
       commands:
           - "[ -d /www ]"
           - "chmod u+x %BUILD_PATH%/bin/console"
           - "%BUILD_PATH%/bin/console build"
```

When a one of commands fails, the remaining ones are not run.

#### Each new command forgets about what was before

So if you want cd to directory and then run script there, combine those two commands into one like:

```yml
setup:
    shell:
        commands:
            - "cd %BUILD_PATH% && php artisan migrate"
```

[See variables which you can use in shell commands](../interpolation.md)

Commands expand secrets as well, so a secret value can be used directly in a command:

```yml
setup:
    shell:
        commands:
            - "echo TOKEN=%SECRET:mytoken%"
```

Note that the secret value becomes a part of the command line, so treat it as visible to everyone who can
see the build log and the process list on the build machine.

### Additional Options

The following general options can also be used:

* **allow_failures** [bool, optional] - If true, allow the build to succeed even if this plugin fails.
