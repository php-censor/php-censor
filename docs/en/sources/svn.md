Automatically building commits pushed to Subversion
===================================================

PHP Censor can build [Subversion](https://subversion.apache.org/) (Svn) repositories. Subversion has no built-in
webhooks, so a build is triggered from a repository hook script by sending an HTTP request to:

```
http://php-censor.local/webhook/svn/<project_id>?branch=<branch>&commit=<commit>&committer=<email>&message=<message>
```

All query parameters are optional:

* `branch` - branch name (default: the project default branch).
* `commit` - revision number or commit hash.
* `committer` - committer name or email.
* `message` - commit message.
* `environment` - [environment](../environments.md) name.

The Svn repository credentials are configured per project (in `build_settings > svn`, see
[configuring a project](../configuring_project.md)) and must be set from the web interface, because they are needed
before the repository is checked out.

Example of a `post-commit` hook (`hooks/post-commit`):

```bash
#!/bin/sh
REPOS="$1"
REV="$2"
curl -s -X POST "http://php-censor.local/webhook/svn/1?commit=$REV"
```

Adjust the project ID and URL to your installation.
