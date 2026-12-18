# Structured Data

Every public page on HSDP carries a JSON-LD block that tells search engines and AI assistants who published the page and where it sits within the site. The [Schema.org Metatag](https://www.drupal.org/project/schema_metatag) module generates it from the Metatag defaults in `config/default/`.

## What Each Page Outputs

| Type | Pages | Set in |
|---|---|---|
| `Organization` (the site, its parent H&S, and Stanford above it) | All public pages | `metatag.metatag_defaults.global.yml` |
| `WebPage` (publisher and breadcrumb) | All public pages. The home page has no breadcrumb. | `metatag.metatag_defaults.global.yml` |
| `WebSite` | Home page | `metatag.metatag_defaults.front.yml` |

Error pages, and content that anonymous visitors can't view, output nothing. `su_humsci_profile_metatags_alter()` removes it.

The `Organization` name is the site name from **Configuration > System > Basic site settings**.

## Reference the Organization

Use these identifiers to point to an organization instead of describing it again:

| Organization | `@id` |
|---|---|
| The current site | `[site:url]#organization` |
| H&S | `https://humsci.stanford.edu/#organization` |
| Stanford University | `https://www.stanford.edu/#organization` |

> **Important:** Do not change these values. Other pages and sites refer to them.

To add a type for a content type, enable the matching submodule with an update hook and set its tags in `metatag.metatag_defaults.node__<CONTENT_TYPE>.yml` (for example, `metatag.metatag_defaults.node__hs_event.yml`). The global tags still apply. In a property such as `organizer` or `publisher`, set only `@type` to `Organization` and `@id` to `[site:url]#organization`.

> **Warning:** The Metatag form has no field for the parent of a parent organization. Saving the Global defaults in the admin UI and exporting them removes Stanford University. Edit `schema_organization_parent_organization` in the YAML file instead.

## Breadcrumb

The breadcrumb exists only in the structured data. `MenuBreadcrumbList` in `su_humsci_profile` builds it from the main menu: the home page, the menu links above the current page, then the current page. It leaves out menu links that have no page on the site and links that anonymous visitors can't open.

## Validate the Output

Paste the source of a page into the [Schema Markup Validator](https://validator.schema.org/). The validator shows the `Organization` inside the `WebPage` publisher, because both use the same `@id`.
