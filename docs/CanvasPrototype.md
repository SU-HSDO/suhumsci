# Drupal Canvas Prototype

> **Audience:** Developers evaluating whether HSDP can move from Layout Builder and Paragraphs to Single Directory Components (SDC) and Drupal Canvas. This is an experimental prototype. Run it on a local site only.

## Overview

The prototype answers one question: can HSDP build pages with Drupal Canvas and a library of HumSci SDCs, and keep the current front-end look?

It covers:

- A library of HumSci SDCs in the `humsci_basic` theme, available to editors in the Canvas component library.
- Canvas content templates for Flexible Page, Event and News Item. Each template renders the node's own fields and exposes Canvas regions that editors fill per node.
- A Drush command that migrates existing Paragraphs content on Flexible Pages into Canvas.
- The Views card and listing patterns (from `hs_layouts`) moved into SDCs, so Views output and Canvas output share one set of templates.
- A curated component library: HumSci SDCs, the `hs_default` Views blocks and the back to top block. Other block plugins are hidden from editors.
- Kernel tests and a Playwright suite that drives the Canvas editor.

## Where the Code Lives

| Piece | Location |
| --- | --- |
| Glue module (templates, migration, demo content, hooks) | `docroot/modules/humsci/hs_canvas/` |
| Editor SDCs | `docroot/themes/humsci/humsci_basic/components/` |
| Views pattern SDCs (hidden from editors) | `docroot/themes/humsci/humsci_basic/components/patterns/` |
| Canvas config, content templates, slot fields | `config/default/` (`canvas.*`, `field.*.canvas_slot_*`) |
| Kernel tests | `docroot/modules/humsci/hs_canvas/tests/src/Kernel/` |
| Playwright suite | `tests/playwright/` |

## Run the Prototype

1. Check out the prototype branch and install dependencies:

    ```bash
    composer install
    ```

1. Import configuration on the local default site:

    ```bash
    drush @default.local cim -y
    drush @default.local cr
    ```

1. Build the content templates, generate demo content and migrate it to Canvas:

    ```bash
    drush @default.local hs-canvas:demo
    ```

1. Log in and visit the demo pages:

    ```bash
    drush @default.local uli
    ```

    - `/canvas-demo-legacy-flexible-page`: a Flexible Page with every common Paragraph type, migrated to Canvas
    - `/events/canvas-demo-event-1`: an Event rendered by the Event content template
    - `/news/canvas-demo-news-1`: a News Item rendered by the News content template
    - `/canvas/editor/node/<NID>`: the Canvas editor for any of those nodes. Example: `/canvas/editor/node/2`

> **Tip:** To compare against the legacy rendering, turn the content templates off and reload the page. The Paragraphs and Layout Builder data is kept, so the old display returns. Run the command again with `on` to switch back.
>
> ```bash
> drush @default.local hs-canvas:template-status off
> ```

## Drush Commands

| Command | Purpose |
| --- | --- |
| `hs-canvas:demo` | Build templates if missing, generate demo content, migrate the generated Flexible Pages |
| `hs-canvas:generate-legacy` (`hscg`) | Create demo Flexible Pages, Events and News Items using the legacy fields |
| `hs-canvas:templates` (`hsct`) | Rebuild the three content templates from code |
| `hs-canvas:migrate [<NIDS>] --dry-run` (`hscm`) | Convert Flexible Page Paragraphs into Canvas regions. Example: `hs-canvas:migrate 2,3 --dry-run` |
| `hs-canvas:template-status <on\|off>` | Turn all content templates on or off. Example: `hs-canvas:template-status off` |
| `hs-canvas:curate-library` | Enable allowlisted block components and disable the rest. Components Canvas disabled itself stay disabled |

> **Warning:** `hs-canvas:templates` deletes and recreates the templates. Any edits made to a template in the Canvas UI are lost.

## Architecture

### Content Templates and Exposed Regions

Canvas content templates replace the node's full view mode. Each template links SDC props to node fields, and exposes one or more regions stored in `component_tree` fields named `canvas_slot_*`.

- **Flexible Page:** a hero region (`canvas_slot_hero`), the page title, and a content region (`canvas_slot_content`). The legacy fields (`field_hs_page_components`, `field_hs_page_hero`, the Layout Builder override) are hidden from the node form while the template is enabled. Their data is kept.
- **Event and News Item:** the existing fields render through the `page-layout-image` SDC. An "Additional content" region below lets editors add Canvas components per node.

Canvas only links props to fields with a matching shape. Smart Date and the News date have no linkable shape, so `hs_canvas` adds computed string fields (`hs_canvas_event_when`, `hs_canvas_news_date`) that render the date through a formatter.

### SDC Library

Editor components live in three groups: HumSci Content, HumSci Heroes and HumSci Layout. Each passes the Canvas component requirements: titles, examples for required props, and Canvas image and link prop types.

The existing theme CSS targets `.paragraph-item.ptype-*` wrappers. Content SDCs output the same wrapper so the current styles apply without SCSS changes.

The `page-wrapper` SDC outputs the `<article class="node ...">` wrapper that `node.html.twig` provided. Canvas content templates bypass `node.html.twig`.

### Paragraph Migration

`ParagraphToCanvasMigrator` maps Paragraph types to SDCs: text area, postcard, accordion, callout box, spotlight, testimonial, color band, hero image, banner, gradient hero, collection, timeline and Views (to the matching Views block component). Carousels migrate their first slide only. The migrator saves a new node revision, so you can revert a migrated node from its revisions tab.

### Hooks

`HsCanvasHooks` does the following:

- Swaps the Canvas rich text format to `basic_html`, so headings and links survive.
- Hides the page title block inside the Canvas editor preview, which otherwise shows the title twice.
- Disables any newly discovered block component that is not on the allowlist.

## Testing

### Kernel Tests

The kernel tests confirm that every editor SDC passes the Canvas requirements checker and that internal pattern components stay hidden. They need a MySQL test database:

```bash
SIMPLETEST_DB=mysql://<USER>:<PASSWORD>@localhost/<TEST_DB> vendor/bin/phpunit -c docroot/core docroot/modules/humsci/hs_canvas/tests
# Example, with a test database named hs_canvas_phpunit:
SIMPLETEST_DB=mysql://<USER>:<PASSWORD>@localhost/hs_canvas_phpunit vendor/bin/phpunit -c docroot/core docroot/modules/humsci/hs_canvas/tests
```

### Playwright

The suite creates its own content through Drush, drives the Canvas editor in headless Chromium, and checks the front end as an anonymous user.

```bash
cd tests/playwright
npm install
npx playwright install chromium
npx playwright test
```

| Variable | Default | Purpose |
| --- | --- | --- |
| `BASE_URL` | `http://suhumsci.test` | Site to test |
| `DRUSH_ALIAS` | `@default.local` | Drush alias used for setup and login |
| `HOST_RESOLVER` | on | Set to `off` if the site hostname resolves in Chromium without help |

## Known Gaps

- **Image cropping:** Canvas images use the Canvas responsive image styles, not the legacy crop styles. Card images crop differently from the legacy display.
- **Unsupported Paragraphs:** sliders, galleries, maps and private Paragraph types are not migrated. Carousels keep their first slide only.
- **Duplicated pattern markup:** the Views pattern twig exists in both `hs_layouts` and the `humsci_basic` SDCs. Removing the `hs_layouts` copies requires removing ui_patterns from Display Suite views.
- **Wrapper shim:** the `.paragraph-item` wrappers in SDCs keep the CSS working but tie components to Paragraph class names. Move the styles to component CSS before production use.
- **Multisite config:** Canvas generates a component config entity for every block plugin, including site-specific blocks. Exporting from one site into `config/default` doesn't scale across HSDP sites. A production rollout needs those entities generated per site or ignored.
- **Canvas Pages:** Site Managers get a 403 from the Canvas Pages API in the editor. The prototype doesn't use Canvas Pages.
- **Legacy code:** Layout Builder and Paragraphs remain installed and enabled. Person, Course, Publication and other content types still use Layout Builder.
- **Sidebar menu:** the legacy Flexible Page, Event and News displays place the section menu (`menu_block:main`) in a Layout Builder sidebar. The content templates don't include it, so pages lose the sidebar and the content spans the full width.
- **Page titles:** the Flexible Page template always shows the title. Pages that hide it through a Layout Builder override, such as a site's home page, show it twice.
- **Per-node Layout Builder overrides:** the migration converts Paragraphs only. Blocks placed in a node's own Layout Builder layout are not converted.
- **Event and News fields:** the templates cover the fields the demo content uses. Event contact, speaker, event link, map link, stream and video fields, and the News source link, don't render. Multi-value fields such as Event Sponsor run together on one line.
- **Card styles and image credits:** linked vertical postcards lose their title bar, and media image credits don't show on cards, banners or spotlights.

## Rollout

Syncing a production site to local with `drush drupal:sync` imports the Canvas config and turns the templates on for every Flexible Page, Event and News Item. Flexible Pages show only their title until you run `hs-canvas:migrate`. Before any shared deployment:

- Ship the content templates disabled and enable them per site after migration succeeds.
- Run `hs-canvas:migrate --dry-run` on each site first. It reports pages that fail validation and Paragraph types it skips.
- Generate block component config per site instead of exporting it to `config/default`. Site-built Views (`custm_*`) only exist on their own site.
- Keep a rollback path: `hs-canvas:template-status off` restores the legacy display, but edits made in Canvas after migration exist only in Canvas.
