Automatically building commits pushed to Mercurial
==================================================

PHP Censor can build [Mercurial](https://www.mercurial-scm.org/) (Hg) repositories, including repositories hosted on
Bitbucket (see [Bitbucket (Hg)](bitbucket.md)).

Since Mercurial has no built-in webhook support, trigger a build from your repository hook (for example the
`changegroup` hook) by sending an HTTP request (GET or POST) to:

```
http://php-censor.local/webhook/hg/<project_id>?branch=<branch>&commit=<commit>&committer=<email>&message=<message>
```

All query parameters are optional:

* `branch` - branch name (default: the project default branch).
* `commit` - commit hash.
* `committer` - committer email.
* `message` - commit message.
* `environment` - [environment](../environments.md) name.

Example of a Mercurial hook (`.hg/hgrc`):

```ini
[hooks]
changegroup.php-censor = curl -s -X POST "http://php-censor.local/webhook/hg/1?branch=$HG_BRANCH&commit=$HG_NODE"
```

Adjust the project ID and URL to your installation.
