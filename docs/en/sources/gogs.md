Automatically building commits pushed to Gogs
=============================================

If you would like your builds to run automatically whenever there is a commit or other similar activity in your
[Gogs](https://gogs.io/) repository, perform the following steps:

1. Log into PHP Censor.
2. Open your Gogs project (project type "Gogs").
3. Copy the webhook URL shown in the "Webhooks" box on the left of the project page. It has the form
   `http://php-censor.local/webhook/gogs/<project_id>`.
4. Log into Gogs and open the repository settings.
5. Go to "Webhooks" and click "Add Webhook" -> "Gogs".
6. Set the "Payload URL" to the URL copied from PHP Censor and choose the content type `application/json`
   (`application/x-www-form-urlencoded` is supported as well).
7. Select the events which you want to trigger a PHP Censor build: "Push events" (recommended) and, if needed,
   "Pull request events".
8. Click "Add Webhook" and verify that the test delivery was successful.

Pull request events
-------------------

Pull request webhooks are used to include branches in [environments](../environments.md): create labels of the form
`env:<environment-name>` (for example `env:test`) and add them to the pull request. The branch of the pull request is
then added to (or removed from) the matching environment.
