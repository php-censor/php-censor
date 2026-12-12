Plugin Git
==========

Runs git command for an specific branch. Supports `merge`, `tag`, `pull` and `push` commands

Configuration
-------------

### Options

The plugin is configured per branch: the top-level keys are branch names, and the build only runs the actions of the
branch it is building. Each action has its own options:

* **merge** - Checks out the given branch and merges the built branch into it:
    * **branch** [string, required] - The branch to check out and merge into.
* **tag** - Creates a tag:
    * **name** [string, optional] - Tag name (supports [interpolation](../interpolation.md), default: current date and time
      in the `Ymd-His` format).
    * **message** [string, optional] - Tag message (supports interpolation, default: a generated message).
* **pull** / **push** - Pulls/pushes the branch:
    * **branch** [string, optional] - Branch name (default: the branch being built).
    * **remote** [string, optional] - Remote name (default: `origin`).

### Examples

```yml
complete:
    git_step:
        plugin: git
        master:           #<-- branch
            tag:          #<-- action
                name: "release-%BUILD_ID%"     #<-- Action options
                message: "Build %BUILD_ID%"
        develop:
            pull:
                remote: origin
            push: {}
```
