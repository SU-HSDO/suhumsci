# Credentials

This document lists the credentials HSDP uses, where each one is stored, and what reads it. It never holds credential values. Never commit a credential value to this repository.

## Where Credentials Are Stored

| Location | How to change it |
|---|---|
| Acquia environment variables | Acquia Cloud UI (the environment's **Variables** page) or `acli api:environments:variable-update`. Set per environment. |
| `/mnt/gfs/humscigryphon.<ENV>/secrets.settings.php` | SSH to the environment and edit the file. It applies to every site on that environment. A per-site file at `/mnt/gfs/humscigryphon.<ENV>/<SITENAME>/secrets.settings.php` applies to one site. |
| Key entities in each site's database | `/admin/config/system/keys` on the site. See [Credentials Entered in the Site UI](#credentials-entered-in-the-site-ui). |
| Files under `/mnt/gfs/humscigryphon.<ENV>/nobackup/apikeys/` | SSH to the environment. |
| GitHub Actions secrets | Repository settings, or `gh secret set`. |
| Tugboat repository environment variables | Tugboat UI, repository settings. |

> **Important:** A `putenv()` call in `secrets.settings.php` overrides an Acquia environment variable with the same name. When you move a value to an Acquia environment variable, remove it from `secrets.settings.php`.

## Credential Reference

### Environment Variables and Settings

| Name | Stored in | Used by |
|---|---|---|
| `REAL_AES_ENCRYPTION` | Acquia environment variable (all environments), GitHub Actions secret, Tugboat | The `real_aes` key and encryption profile. See [Encryption Key](#encryption-key). |
| `SLACK_NOTIFICATION_URL` | Acquia environment variable or `secrets.settings.php`, GitHub Actions secret | Slack notifications from SWSDC drush commands and GitHub Actions workflows. |
| `SITEIMPROVE_USERNAME`, `SITEIMPROVE_API_KEY` | `secrets.settings.php` or Acquia environment variable | `docroot/sites/settings/global.settings.php`, for the Siteimprove integration. |
| `HS_ALGOLIA_FEDERATED_APP_ID`, `HS_ALGOLIA_FEDERATED_WRITE_KEY`, `HS_ALGOLIA_FEDERATED_SEARCH_KEY` | Acquia environment variable (production only) | `docroot/sites/settings/algolia.settings.php`, for the Training Hub index. See [Algolia Search](AlgoliaSearch.md). |
| SAML service provider certificate and key, workgroup API certificate and key | Files under `nobackup/apikeys/saml/` | `docroot/sites/settings/saml.settings.php`. |

### Credentials Entered in the Site UI

Site administrators enter these on each site. Each is stored as a Key entity in the site's database.

| Credential | Where it is entered | Used by |
|---|---|---|
| CAP client secret | `/admin/config/importers/capx/creds` | `hs_capx`. See [CAP Profiles Importer](CapImporter.md). |
| Algolia API key | The `hs_algolia` settings form | `hs_algolia`. See [Algolia Search](AlgoliaSearch.md). |

When you create a Key entity for a credential, set **Key provider** to **Encrypted Configuration** and choose the `real_aes` encryption profile. The default provider, **Configuration**, stores the value in the database unencrypted.

### Shield

The Shield username and password for dev and stage are in `key.key.hs_shield_key`, which is committed to `config/default` and encrypted with `REAL_AES_ENCRYPTION`. Every deploy imports it, so it must be re-encrypted and committed whenever `REAL_AES_ENCRYPTION` changes.

### CI and Previews

| Name | Stored in | Used by |
|---|---|---|
| `ACQUIA_KEY`, `ACQUIA_SECRET` | GitHub Actions secrets | Workflows that call the Acquia Cloud API. |
| `SSH_KEY`, `KNOWN_HOSTS` | GitHub Actions secrets | Workflows that connect to Acquia over SSH. |
| `PREVIEWSITE_USERNAME`, `PREVIEWSITE_PASSWORD` | Tugboat | The administrator account `.tugboat/config.yml` creates on each preview. |

## Encryption Key

Credentials stored as Key entities are encrypted with Real AES (AES-256), using the key in the `REAL_AES_ENCRYPTION` environment variable. The `key.key.real_aes` config reads the variable, and the `real_aes` encryption profile uses that key. The custom **Encrypted Configuration** key provider (`su_humsci_profile/src/Plugin/KeyProvider/EncryptedConfigKeyProvider.php`) encrypts a value when it is saved and decrypts it when it is read.

Dev, stage and production share one key, because databases are copied between them. CI and Tugboat use the same key so production database copies can be decrypted there.

### Use the Encryption Key Locally

`drush sws:keys` does not provide `REAL_AES_ENCRYPTION`. Without it, `docroot/sites/settings/global.settings.php` generates a random key on each request: sites still load, but encrypted credentials can't be read and the CAP importers log a notice instead of running.

To work with encrypted credentials locally, copy the value from the Acquia Cloud UI (any environment's **Variables** page) or from Tugboat, and add it to `docroot/sites/settings/local.settings.php`, which is not committed:

```php
putenv('REAL_AES_ENCRYPTION=<ENCRYPTION_KEY>');
```

> **Note:** A database copied before the key was last rotated can only be decrypted with the key that was in use at the time.

## Rotate the Encryption Key

Changing `REAL_AES_ENCRYPTION` on its own makes every encrypted credential unreadable. Instead, move the credentials onto a temporary key that holds the old value, change the variable, then move them back. The scripts are in `scripts/encrypt-rotation/`. Each one runs on every site of an environment and writes logs to `scripts/encrypt-rotation/logs/`.

> **Warning:** Do not deploy or merge to the development branch from step 2 until the new `key.key.hs_shield_key` is deployed. A deploy deletes the temporary encryption profile, and keys still on it can no longer be read. Copy no databases between environments and save no credentials on any site during the same window.

### Prepare

1. Generate a new key and store it, and the current key, in the team password manager. Keep the current key for as long as database backups taken before the rotation are kept.

    ```bash
    openssl rand -base64 48 | tr -dc 'A-Za-z0-9' | head -c 32
    ```

1. Check the current state of every site:

    ```bash
    scripts/encrypt-rotation/run.sh inventory <ENV>

    # Example:
    scripts/encrypt-rotation/run.sh inventory prod
    ```

### Rotate Each Environment

Rotate dev, then stage, then production. Finish every step on one environment before you start the next.

1. Add the Acquia environment variable `REAL_AES_ENCRYPTION_OLD` with the **current** value.
1. Move every encrypted key onto a temporary key that reads `REAL_AES_ENCRYPTION_OLD`:

    ```bash
    scripts/encrypt-rotation/run.sh step2 <ENV> --dry-run
    scripts/encrypt-rotation/run.sh step2 <ENV>
    ```

1. Set `REAL_AES_ENCRYPTION` to the new value.
1. Re-encrypt every key with the new value and delete the temporary key:

    ```bash
    scripts/encrypt-rotation/run.sh step4 <ENV> --dry-run
    scripts/encrypt-rotation/run.sh step4 <ENV>
    ```

1. Run the inventory again and confirm every site shows the new key fingerprint and every key decrypts.
1. Delete `REAL_AES_ENCRYPTION_OLD`.

Both scripts stop at the first problem, verify every value after saving it, can be run again safely, and never print key values. Re-run only the sites that failed with `--sites <FILE>`.

### Finish

1. Copy the `key_provider_settings.key_value` of `key.key.hs_shield_key` from any rotated site into `config/default/key.key.hs_shield_key.yml`, and deploy it.

    ```bash
    drush @<SITENAME>.<ENV> config:get key.key.hs_shield_key key_provider_settings.key_value

    # Example:
    drush @aaai.dev config:get key.key.hs_shield_key key_provider_settings.key_value
    ```

1. Update `REAL_AES_ENCRYPTION` in the GitHub Actions secrets and in Tugboat, then rebuild the Tugboat base preview.
