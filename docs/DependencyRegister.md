# Dependency Register

This register lists every direct Composer dependency held back from what upstream offers, why, and what would let it move. The weekly [Dependency Update Review](DependencyUpdateReview.md) reads and updates it. It lists current holds only: remove an entry when the hold is lifted, since git history keeps the record.

An entry belongs here when either applies:

- **Held version:** the `composer.json` constraint is narrower than the package's current major (an exact version or a tilde constraint) to avoid a known problem.
- **Held major version:** a newer major version exists and the constraint has not been raised.

Not listed: Drupal core and the `drupal/core-*` packages that track it, whose minor and major upgrades follow [Upgrading Drupal Core](DrupalCoreUpgrades.md), and libraries defined inline under `repositories` in `composer.json`, whose version is set there.

Each entry has:

- **Held At:** the constraint in `composer.json`.
- **Reason:** one line, linking public upstream issues where they exist. "Not evaluated" is a valid reason: it means no one has reviewed the new major yet.
- **Revisit When:** a condition the review can check, such as an upstream fix or release.
- **Ticket:** the internal ticket that tracks the work, when one exists. Details this public repository can't hold belong in the ticket.

## Held Versions

| Package | Held At | Reason | Revisit When | Ticket |
|---|---|---|---|---|
| `drupal/menu_admin_per_menu` | `1.7.0` | 1.8.0 removed `menu_admin_per_menu_filter_parent_options()`, which Menu Link Weight calls, so site managers lose the menu link weight widget on node forms ([Menu Link Weight #3606999](https://git.drupalcode.org/project/menu_link_weight/-/work_items/3606999)). | Menu Link Weight no longer depends on the removed function, and the ticket's other conditions are met. | [HSD8-2055](https://stanfordits.atlassian.net/browse/HSD8-2055) |
| `drupal/views_bulk_operations` | `4.3.4` | 4.4.0 broke custom actions that extend VBO actions and removed update hooks needed for config schema ([#3553049](https://www.drupal.org/project/views_bulk_operations/issues/3553049)). The "disable select all" patch ([#3109367](https://www.drupal.org/project/views_bulk_operations/issues/3109367)) only applies to 4.3.x. | Custom actions are updated for 4.4.x and the patch is rerolled or merged upstream. | [HSD8-1958](https://stanfordits.atlassian.net/browse/HSD8-1958) |
| `drupal/shortcut_menu` | `3.0.0-beta7` | 3.0.0-beta8 causes a fatal error when the shortcuts menu is shown: its `$entityTypeManager` property type conflicts with core's `ShortcutLazyBuilders`. | A release after 3.0.0-beta8 fixes the property type, or the ticket resolves it with a patch. | [HSD8-1956](https://stanfordits.atlassian.net/browse/HSD8-1956) |
| `leongersen/nouislider` | `15.5.1` | Not recorded. Pinned during the Drupal 10.3 upgrade. | The reason is found, or a newer 15.x is tested. | None |
| `drupal/colorbox` | `~2.2.1` | Set by the Colorbox 2.2.x upgrade, which moved the JavaScript library to the Turbojet fork. Blocks 2.3.x, and it isn't recorded whether that was intended. | Someone confirms whether `^2.2.1` was intended. | [HSD8-1951](https://stanfordits.atlassian.net/browse/HSD8-1951) |

## Held Major Versions

| Package | Held At | Reason | Revisit When | Ticket |
|---|---|---|---|---|
| `composer/installers` | `^1.9` | The inline `nolimits4web/swiper` package definition requires `composer/installers` 1.x. Otherwise not evaluated. | The swiper package definition no longer requires 1.x. | None |
| `cweagans/composer-patches` | `^1.7` | Not evaluated. 2.x changes how patches are resolved and adds a patches lock file, which affects every patch in the codebase. | The upgrade is planned on its own. | None |
| `drupal/editoria11y` | `^2.0` | 3.x needs discovery first. Default config customizes its settings. | The discovery ticket recommends an approach. | [HSD8-1953](https://stanfordits.atlassian.net/browse/HSD8-1953) |
| `drupal/extlink` | `^2.0` | Upgrade planned on its own ticket. | The ticket's upgrade merges. | [HSD8-1954](https://stanfordits.atlassian.net/browse/HSD8-1954) |
| `drupal/js_cookie` | `^1.0` | Being removed instead of upgraded: no enabled module uses it, and an update hook uninstalls it from all sites. | The uninstall has deployed to production. Then remove the package. | [HSD8-2044](https://stanfordits.atlassian.net/browse/HSD8-2044) |
| `drupal/swiper_formatter` | `^2.0` | Not evaluated. | The upgrade is planned on its own. | None |
| `drupal/ui_patterns` | `^1.10` | 2.x is a rewrite built on single-directory components, and custom modules integrate with 1.x (`ui_patterns_field_variants` and others). | The discovery ticket recommends an approach. | [HSD8-1957](https://stanfordits.atlassian.net/browse/HSD8-1957) |
| `drupal/upgrade_status` | `^4.0` | Not evaluated. Development dependency only. | The upgrade is planned on its own. | None |
| `su-sws/drupal-dev` | `^11` | Not evaluated. Development dependency only. | The upgrade is planned on its own. | None |
