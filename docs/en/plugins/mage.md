Plugin Mage
===========

Triggers a deployment of the project to run via [Mage](https://github.com/andres-montanez/Magallanes) (Magallanes).

**Magallanes is archived and no longer maintained.** Its maintained fork, Hermod, has its own plugin: [hermod](hermod.md).

Configuration
-------------

Mage must be installed locally in your project as it is not provided by PHP Censor.

### Options

* **env** [string, required] - The environment name.

### Examples

```yml
success:
    mage_step:
        plugin: mage
        env: production
```
