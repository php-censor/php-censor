Periodical builds
=================

You can create periodical builds for your projects. For starting use periodical builds you should create config 
`app/periodical.yml` and run **one of the workers** with option `--periodical-work|-p`: 
`./bin/console php-censor:worker -v --periodical-work` (With cronjob worker feature starts work automatically).

Alternatively, you can run the `php-censor:periodical-builds` command from a cronjob. It creates the periodical builds
and adds them to the queue, while the builds are still run by a worker:

```
./bin/console php-censor:periodical-builds -v
```

Periodical builds config example:

```yml
projects:
    1:                    # Project id
        branches:         # Branch list for periodical build
            - master
            - release-1.0
            - release-2.0
        interval: P1W     # Interval to build project if no other builds (from webhook, manual etc.).Used format of PHP DateInterval class. See: http://php.net/manual/ru/dateinterval.construct.php
    12:                   # Another project id
        branches:
            - master
        interval: PT12H
```
