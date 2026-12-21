# Configuration Management

The platform uses a combination of contributed and custom modules to manage configuration safely across 100+ sites, balancing global control with site-level flexibility.

## config_ignore

- Prevents import and export of configuration that should be editable on individual sites, such as blocks, displays, and site-specific settings (homepage, 404, analytics, permissions).
- If a config is ignored and needs to be changed across all sites, changes must be made directly on the site or via a database update hook.
- Exception rules allow selective import/export of configs even if a broad ignore pattern is present.
- Rules can match whole configs (`block.block.*`) or a single property (`config.name:property`, such as `field.field.node.hs_basic_page.field_hs_page_components:settings.handler_settings`). Prefer a property-level rule when only one key should diverge per site.
- Rules are added by hand-editing `config/default/config_ignore.settings.yml`; the `_core.default_config_hash` value is not recomputed for hand edits.
- Local sites apply the same rules as production. After a sync, a local site keeps that site's customisations through every config import, the way a deploy keeps them on production, so the local site looks and behaves like the live one.
- To change one of the defaults these rules protect, turn on the `local_defaults` split. Its patch removes 28 rules, including role permissions, node and media displays, Asset Injector code and menu position rules, so imports and exports include those configs. See [Change a Protected Default](#change-a-protected-default).
- Local settings files (`local.settings.php` and `default.local.settings.php`) set `$settings['config_ignore_storage'] = 'active'`. `config_ignore` then reads its rules from active configuration, including the `local_defaults` patch when the split is on, for both imports and exports. By default it reads them from sync storage (`config/default/config_ignore.settings.yml`), which would apply a split's patch on import but bypass it on export. CI, Tugboat and Acquia don't turn on `local_defaults`, so their active and sync rules are identical.

### Change a Protected Default

A change to a protected config in `config/default` reaches new sites only. Existing sites keep their own version, so change those with a database update hook, as described above.

While `local_defaults` is on, imports also delete config the site created itself (`custm_` fields, views and so on), as `hs_config_partial` is turned off. Otherwise the export would write that config into `config/default`. Use a local site whose customisations you don't need, or sync it again afterwards.

1. In `docroot/sites/settings/local.settings.php`, turn on the split:
	 ```php
	 $settings['config_ignore_storage'] = 'active';
	 $config['config_split.config_split.local_defaults']['status'] = TRUE;
	 ```
	 Local settings files copied from `default.local.settings.php` before `config_ignore_storage` was added don't set it. Without it, the export skips the configs you change.
1. Rebuild the cache and import once: `drush cr`, then `drush ci -y`. This applies the split's rules.
1. Turn off the deletion protection in the same file, then rebuild the cache and import twice: `drush cr`, then `drush ci -y && drush ci -y`. This replaces the local site's configuration with `config/default`.
	 ```php
	 $config['hs_config_partial.settings']['enabled'] = FALSE;
	 ```
	 Importing with the protection off before the split's rules apply fails, because the site's displays are still protected but the fields they use would be deleted.
1. Make the change through the Drupal UI or configuration API, then export: `drush cex -y`. Check with `git status` that only the configs you meant to change were written.
1. Remove the `local_defaults` and `hs_config_partial` lines, then `drush cr` and `drush ci -y && drush ci -y`. The rules and the protection return to production's.
1. The local site still has the `config/default` versions of the protected configs, and not the config it created itself. To match production again, sync it: `drush drupal:sync --site=<SITENAME>`.

> **Note:** Before `local_defaults`, these rules were removed and `hs_config_partial` was off on every local site, so local imports replaced each site's customisations with `config/default` and deleted config the site created itself. A local site imported that way keeps those changes until it is synced again.

### Ignoring a Single Key of New Configuration

A pattern can target one key of a configuration object using colon syntax, such as `views.view.hs_*:status`. For configuration that already exists on a site, the site's value is kept and the value from `config/default` is discarded, which is what you would expect.

New configuration behaves differently. When the object does not yet exist in a site's active storage, `config_ignore` removes the ignored key from the imported data instead of preserving it. Drupal then applies its own default for that key. For a configuration entity, `status` defaults to enabled, so shipping a new entity with `status: false` and a `:status` ignore pattern creates it **enabled** on every site.

This only affects sites that already exist. A newly provisioned site installs from `config/default` directly, because the install profile's `config/sync` is a symlink to it, and that path writes the sync storage without applying any `config_ignore` transform. New sites therefore get the shipped value.

Add a deploy hook that sets the intended value whenever you add a per-key pattern for configuration that does not exist yet. See [Deploy Hooks and Post-Config-Import Operations](#deploy-hooks-and-post-config-import-operations). The Algolia search server and index do this. See [Algolia Search](AlgoliaSearch.md).

> **Tip:** Shipping the same configuration in a module's `config/install` covers one more case, a manual `drush en` on a site where the configuration does not exist yet. Keep the two copies identical so both paths produce the same result. Drupal does not overwrite an existing entity's `uuid` on import, so a drifted `uuid` is kept rather than reported.

> **Important:** Excluding one key also unlocks the entire configuration form in production. The `hs_config_readonly` check treats any ignored configuration as editable and has no key-level granularity, so a single ignored key makes every other key on that form editable by anyone with the relevant permission.

## config_split

- Manages environment-specific configuration and modules (dev, stage, prod, local, ci, etc.).
- Splits can be patch-based or complete splits in 2.x and use the config transformation pipeline for safe, granular config management.
- Ensures modules like `acquia_connector`, `purge`, and `stage_file_proxy` are enabled/disabled per environment.
- Tugboat does not use a split for `stage_file_proxy`. It enables the module with Drush and lists it in `$settings['config_exclude_modules']` so config import does not uninstall it. See [Tugboat Previews](Tugboat.md#files).

## config_readonly & hs_config_readonly

- `config_readonly` locks the majority of configuration editing via the UI, ideal for production.
- `hs_config_readonly` allows dynamic unlocking of configs that are ignored, so site admins can edit only what's intended.

## hs_config_prefix

- Automatically prefixes new site-created config entities (vocabularies, content types, views, menus, etc.) with `custm_` to distinguish site-specific config from global product config. Form and view displays are excluded.
- Product-level config uses the `hs_` prefix.
- The prefix is set by the dev, staging, and prod config splits. It is empty in `config/default`, so config created locally is not prefixed unless one of those splits is enabled.
- The prefix is added when the entity is saved, after form validation, and only for config created through the UI. Config created via drush or during site install is not prefixed.
- To keep the prefixed ID within database column limits, the machine name field on add forms is shortened by the length of the prefix (e.g., 26 characters instead of 32 for vocabularies).
- Field names are prefixed separately by Field UI (`field_ui.settings:field_prefix`, also set to `custm_` by the environment splits). `stanford_fields` limits field name length to account for it.

## Partial Config Imports & hs_config_partial

- Partial config imports are used to preserve custom site configuration.
- Partial imports only create or update config, never delete, so customizations are safe **unless** the config is explicitly allowed to be deleted (see below).
- If config needs to be deleted across all sites, a database update hook is required, or you may allow deletion by adding a prefix to the allow-list.
- Previously, partial imports were run using the `--partial` flag with `drush config-import`. With `config_split` 2.x and `config_ignore` 3.x, the config transformation pipeline is used, and `--partial` does not respect these modules.
- The custom `hs_config_partial` module implements partial import behavior using the transformation pipeline. The `--partial` flag is now deprecated and destructive. Do not use it.
- The `acquia.settings.php` enables the `hs_config_partial` enabled setting on all Acquia environments, in addition to `config_split` to ensure this stays on. The `local` split turns it on for local sites too, so local imports keep config a site created, as deploys do.
- The partial import also prevents any configuration that would be deleted by `config_split` when switching between different splits, including configuration attached to a module getting uninstalled. If a module is being uninstalled but associated configuration is blocked from deletion, the config import will fail. This means all module uninstalls need to take place before the config import step, **unless** the config is explicitly allowed to be deleted via the `hs_config_partial_allow_delete` setting.
- Deletion of specific configurations is allowed through the `hs_config_partial_allow_delete` setting in `docroot/sites/settings/global.settings.php`. This is useful for environment-specific modules managed by Config Split. Config import can then uninstall the module and delete its configuration when switching splits without a database update hook. For example, `'seckit.'` allows removal of `seckit.settings` when switching from an Acquia split to local. Prefixes match the beginning of configuration names; wildcards are not supported.
- For more information see the [hs_config_partial module README](../docroot/modules/humsci/hs_config_partial/README.md).

## New Sites vs Existing Sites

New and existing sites receive configuration through different paths, which makes it possible to apply a change only to sites provisioned from that point forward.

- New sites are installed with `drush si su_humsci_profile` (see [NewSite.md](NewSite.md)). The core installer imports `config/default` directly, without the transformation pipeline, so `config_ignore` and `config_split` do not apply during installation. New sites receive every config in `config/default`, including configs that are ignored on later imports (blocks, roles, etc.).
- The install profile's `config/sync` directory is a symlink to `config/default`, so the platform configuration lives in one place. Editing `config/default` is the only change needed.
- To make a value apply only to newly provisioned sites, set it in `config/default` and add a `config_ignore` rule for it (property-level where possible) so deploys never overwrite it on existing sites. Existing sites keep their current value, still changeable per site or via a database update hook; sites installed after the change start with the new value. For example, to limit Spotlight slides only on new sites, set the cardinality in `config/default/field.storage.paragraph.field_hs_sptlght_sldes.yml` and add the rule `field.storage.paragraph.field_hs_sptlght_sldes:cardinality`.
- Because `config_ignore` reads its rules from sync storage during an import, a new rule and the config change it protects can ship together in a single `drush ci`.
- Site copies (see [CopySite.md](CopySite.md)) inherit the source site's active configuration, not the values in `config/default`, so a copied site does not pick up new-site values.


## Deploy Hooks and Post-Config-Import Operations

Some operations must run after config import has completed. For example, granting permissions tied to a new content type that is itself created by config import. `hook_update_N()` runs before config import, so those operations will fail or be rolled back if placed in an update hook.

Use `hook_deploy_NAME()` (in a `MODULE.deploy.php` file) for any operation that depends on configuration existing in active storage first. `drush deploy` and `drush drupal:sync` both run `deploy:hook` automatically after config import. When running updates manually, always include `drush deploy:hook` after `drush config:import`.

See [ADR 0004](architecture/decisions/0004-use-deploy-hooks-for-post-config-operations.md) for the full decision and naming conventions used in this project.

## Best Practices

- Always use standard config import/export commands unless you have a specific reason to bypass `config_ignore` or `config_split`.
- Never use the `--partial` flag on environments with upgraded config modules and `hs_config_partial` enabled.
- For site-specific config changes or deletions, use update hooks or direct site editing.
- For local development, `config_ignore` and `config_split` can be overridden in settings files to match the local environment.
- Running `config-import` twice is a recommended approach. Certain configuration can require a fully completed config import before it is respected, especially with `config_split`.
- Use a database update hook to install or uninstall modules and do not rely on the config-import of the `core.extension.yml` to handle these. For environment-specific modules managed by Config Split, let config import install or uninstall the module and allow deletion of its configuration as described in [Partial Config Imports & hs_config_partial](#partial-config-imports--hs_config_partial). 
- Use `hook_deploy_NAME()` for operations that depend on config import having completed (e.g., permissions for new content types, entity operations tied to new bundles).
- If you need to allow deletion of specific config (e.g., for module uninstalls or legacy cleanup), add the appropriate prefix to the allow-list in `settings.php` as described in the [hs_config_partial module README](../docroot/modules/humsci/hs_config_partial/README.md).


### Export config_split Changes

To safely export configuration changes for a config_split, follow these steps:

1. **Disable all splits (including local):**
	 - In `docroot/sites/settings/local.settings.php`, set:
		 ```php
		 $config['config_split.config_split.local']['status'] = FALSE;
		 ```
	 - Rebuild cache:
		 ```sh
		 drush cr
		 ```
	 - Import default configuration (run twice to ensure all changes are applied):
		 ```sh
		 drush ci -y && drush ci -y
		 ```
	 - This ensures you start from a clean default config state and avoid mixing settings from other splits.

1. **Enable the desired split (e.g., dev):**
	 - In `local.settings.php`, set:
		 ```php
		 $config['config_split.config_split.dev']['status'] = TRUE;
		 ```
	 - Rebuild cache:
		 ```sh
		 drush cr
		 ```
	 - Import configuration for the split (run twice):
		 ```sh
		 drush ci -y && drush ci -y
		 ```

	 > **Note:** SWSDC sets each environment split's status in settings.php, which overrides `drush config-split:activate` and `drush config-split:status-override`. Use `local.settings.php` to enable a split locally.

1. **Make your changes:**
     - Apply the desired configuration changes through the Drupal UI or configuration API. Do not hand-edit split YAML files.

1. **Export configuration:**
	 - Export config:
		 ```sh
		 drush config-export -y
		 ```
	 - Note: Split-specific configuration is not shown in the export output. Use `git status` to verify exported changes in split directories.
     - If multiple splits need identical configuration, export one split first, then copy that exported configuration to the other splits.

1. **Revert split overrides:**
	 - In `local.settings.php`, comment out or remove the split status overrides. This prevents accidental imports/exports using the wrong split in future work.

1. **Restore your environment:**
	 - Import configuration, install a fresh site, or pull down a fresh site as needed. Always ensure the correct splits are enabled before making further changes locally.

**Tips:**
- Always disable all splits and import default config before enabling a new split for export.
- Running config import twice helps ensure all config is fully applied, especially with config_split.
- Use `git status` to confirm exported changes, as split config may not appear in the standard export output.
- `drush config-export --diff` writes split directories like a normal export. It is not a dry run.
- To capture split configuration changed by a module's update hooks, enable the split before updating the module, then run `drush updatedb` and export.
