Upgrade from v2 to v3
=====================

1. [Upgrade your PHP Censor installation to latest v2 release](https://github.com/php-censor/php-censor/blob/release-2.1/README.md#updating) 
(`2.1.*`).
2. [Upgrade your PHP Censor installation to v3](../../../README.md#updating) (`3.0.0`).

Changes to check after upgrading
--------------------------------

* **SSH keys generated for projects are now Ed25519 keys (were RSA).** This applies to new keys only (adding a project,
  or "Generate a new key pair" on its edit page): the keys of existing projects are not changed. If your repository
  hosting only accepts RSA keys (AWS CodeCommit, for example), set the key type in `app/config.yml`:

  ```yaml
  php-censor:
    ssh:
      type: rsa
      strength: 4096
  ```

  `strength` now only applies to RSA keys, and defaults to 3072 bits (was 2048).
