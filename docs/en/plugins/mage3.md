Plugin Mage v3
==============

Triggers a deployment of the project to run via [Mage v3](https://github.com/andres-montanez/Magallanes) (Magallanes).

**Magallanes is archived and no longer maintained.** Its maintained fork, Hermod, has its own plugin: [hermod](hermod.md).

Configuration
-------------

Mage must be installed locally in your project as it is not provided by PHP Censor.

### Options

* **env** [string, required] - The environment name.
* **log_dir** [string, optional] - The directory of the Mage logs, the same as `log_dir` in the Mage configuration. A 
relative path is resolved from the build directory (Default: the build directory). The most recent log of the directory 
is shown in the build log, so use a separate directory for each project.

### Examples

```yml
success:
    mage3_step:
        plugin: mage3
        env: production
        log_dir: /var/log/magephp/my-project
```
