# Visual Regression Testing

The visual regression test (VRT) suite screenshots the same pages in two environments and fails on any visible difference. One suite runs everywhere: on your machine, on Tugboat pull request previews, and against dev, staging and production. Its code lives in `tests/vrt/`, and each site's pages live in `docroot/sites/<SITENAME>/vrt.yml`.

## How It Works

- **Two environments, one run.** Every run compares a reference environment with a test environment. The same browser captures both sides in the same run, so differences between machines cancel out. No baseline screenshots are committed.
- **Literal paths.** Scenarios name exact paths. Pages that exist on every site are in `tests/vrt/global.yml`; each site's own pages are in its `vrt.yml`.
- **Sites in scope.** A site is tested when it has a `vrt.yml` and exists in both environments. A site missing from either side is reported as skipped, never failed.
- **A determinism layer.** Before each screenshot, `tests/vrt/lib/capture.ts` turns off animations and transitions, loads every lazy image (retrying images that fail to load, the last time at a fresh address, since Stage File Proxy can leave an image address redirecting to itself), stops carousels and videos on their first frame, waits for fonts, hides the back-to-top button, has scripts that size elements to their content measure again once everything has loaded, and waits until the page stops changing. It hides no page content: a difference in content shows up as a diff.
- **Strict comparison.** Any differing pixel fails, with a per-pixel tolerance low enough to catch a small text colour change. The one exception is inside images: each environment generates its own image sizes, which differ slightly in every pixel, so images get a wider tolerance that still fails a missing, swapped or re-cropped image. Other noise is fixed at its cause or in the scenario, never by loosening the comparison. See [Fix a Failing Scenario](#fix-a-failing-scenario).
- **A page that didn't load is retaken.** When the server refuses requests the page needs (Tugboat rate-limits previews), a stylesheet or font fails to load from any host (Google Fonts, www-media.stanford.edu), an image is still downloading 20 seconds after the page has loaded (stage can be slow to generate an image size the first time), answers with a gateway error (502, 503 or 504), doesn't load the page within 60 seconds, or answers with a page Drupal didn't generate (Tugboat's status page while a preview rebuilds), the capture is retaken after a pause rather than compared. A Drupal error page (500) is compared: if it's real, it repeats.

## Set Up

1. Install the suite and its browser, once:

    ```bash
    npm ci --prefix tests/vrt
    npx --prefix tests/vrt playwright install chromium
    ```

1. For runs against Tugboat, create a Tugboat access token in the Tugboat dashboard (your user menu, **Access Tokens**) and put it in `tests/vrt/.env`, which `tests/vrt/.gitignore` keeps untracked:

    ```bash
    TUGBOAT_API_TOKEN=<TOKEN>
    ```

Dev and staging need HTTP authentication. The suite reads it from the `hs_shield_key` key with `drush @<SITENAME>.<ENV> key:value-get hs_shield_key`, using your SSH access to Acquia. To use other values, set `VRT_HTTP_USER` and `VRT_HTTP_PASSWORD`.

## Run the Suite

```bash
npm run vrt -- [--ref=<ENV>] [--test=<ENV>] [--site=<SITENAME>]... [--page=<PATH>]...

# Examples:
npm run vrt -- --site=hs_colorful
npm run vrt -- --ref=stage --test=local --site=history --page=/people
npm run vrt -- --ref=tugboat:base --test=tugboat:pr-1234
```

With DDEV, `ddev vrt` runs the same command. `--ref` defaults to `prod` and `--test` to `local`. `--site` and `--page` limit the run and can be repeated; `--exclude=<SITENAME>` leaves a site out. `npm run vrt -- --help` lists every option, and `--list` prints the plan without capturing.

| Environment | Meaning |
|---|---|
| `local` | Your machine |
| `dev`, `stage`, `prod` | Acquia environments, from each site's drush alias in `drush/sites/` |
| `tugboat:base` | The Tugboat base preview |
| `tugboat:pr-<NUMBER>` | The Tugboat preview for a pull request |
| `tugboat:<PREVIEW_ID>` | A Tugboat preview by ID |

The run exits non-zero when any page differs. The Playwright report opens when a local run fails, and `tests/vrt/output/vrt-summary.html` shows a crop around each difference and a thumbnail of the whole page. It shows one failure at a time: step through failures with the arrow keys and through sites with `[` and `]`, or turn on "All failures at once". The Show checkboxes hide the reference, test, difference or whole-page image for every failure.

### Local Sites

Local URLs follow the DDEV rule in the [DDEV instructions](../.ddev/DDEV-README.md#local-sites). For a bare-metal install, set `VRT_LOCAL_URL` to your URL pattern, where `{site}` is the site directory with double underscores replaced by dots and single underscores by dashes:

```bash
VRT_LOCAL_URL=http://{site}.suhumsci.loc
```

Before a local run, the suite asks whether to refresh the local databases of the sites in scope. Refreshing runs `drupal:sync` for each one, which copies production, sanitizes it and runs `drush deploy`. Answer no when your local content is part of what you're testing. `--sync` refreshes without asking and `--no-sync` skips the question. The suite also warns when the compiled theme is older than its source: run `npm run theme-build` first.

A local site that isn't installed or doesn't answer is skipped, with the URL tried and the sync command. Logged-in scenarios use `ddev drush` with DDEV and `vendor/bin/drush` otherwise; set `VRT_DRUSH` to change it.

### Local Configuration

The local config split removes many of production's `config_ignore` rules (see [Configuration Management](Config.md)), so config imports on a local site replace that site's production customisations, such as node displays and role permissions, with `config/default`. Compared with another environment, such a site shows differences nobody made. Before a local run, the suite checks each local site's active `config_ignore` rules and stops if any of production's are missing, naming the sites and rules.

To compare anyway, add `--allow-local-config`. Use it when both sides have the same local configuration, for example when you capture a local site before and after your change.

### Logged-in Scenarios

A scenario with `auth: admin` runs logged in as user 1. The suite runs `drush uli` for each site and environment once per run, follows the one-time link, and reuses the session. A `uli` link logs in even where SAML hides the login form. Logged-in scenarios are skipped on production unless you set `VRT_ALLOW_PROD_LOGIN=1`.

## Write Scenarios

A scenario file is a list. Each entry needs a `path`:

```yaml
# docroot/sites/hs_colorful/vrt.yml
- path: /default-views/people
- path: /
  label: mobile menu open
  viewports: [medium]
  actions:
    - click: .hb-main-nav__toggle
- path: /mixed-pages/mixed-page-raised-cards
  actions:
    - scrollTo: .hb-gallery
  mask:
    - selector: .twitter-embed
      reason: Third-party embed renders differently in each environment
```

| Key | Purpose |
|---|---|
| `path` | Required. The page path, starting with `/` |
| `label` | Tells apart two scenarios with the same path |
| `auth` | `admin` to capture logged in |
| `viewports` | `all`, or a list of `small` (576px), `medium` (768px), `large` (1200px), `xlarge` (1920px). The default is `small` and `large` |
| `waitFor` | A CSS selector to wait for before the actions |
| `actions` | Steps in order: `click`, `hover`, `scrollTo`, `waitFor`, `press` (a key), `delay` (milliseconds), `swapClass` (`selector`, `remove`, `add`) |
| `hide` | Elements to make invisible, keeping their space. Each needs a `reason` |
| `mask` | Elements to cover with a solid box. Each needs a `reason` |
| `remove` | Elements to remove from the layout. Each needs a `reason` |
| `skip` | Environments where the scenario doesn't run: a list of `env` (`local`, `dev`, `stage`, `prod` or `tugboat`) and `reason`. Use it for pages that differ by design, such as the login page locally |
| `script` | A JavaScript module under `tests/vrt/scripts/` that exports `async (page, scenario) => {}`. Keep scripts here, not in `docroot/`, where JavaScript files are public |

A scenario in a site's `vrt.yml` with the same `path` and `label` as one in `tests/vrt/global.yml` replaces the global one on that site, for example to remove a block that changes on every request from that site's homepage.

The capture order is: load the page, apply the determinism layer, `waitFor`, `actions`, `hide`/`mask`/`remove`, `script`, wait for the page to settle, screenshot. Both sides run the same steps.

Every run checks every scenario file before capturing and lists each error with its file and line. `vrt.yml` files are not web-accessible: `docroot/.htaccess` denies `*.yml`.

## Pull Request Check

Pull requests into the development branch get a check named **VRT**, run by `.github/workflows/vrt.yml`. Branch protection on the development branch can require it. Labels decide what it does:

| Label | The check |
|---|---|
| None | Fails: add `vrt:run`, `vrt:rebuild-and-run` or `vrt:skip` |
| `vrt:skip` | Passes as skipped. Use it for pull requests with no front-end impact, and say why in the pull request |
| `vrt:run` | Waits for the Tugboat preview of the head commit, compares the base preview with it, and passes or fails |
| `vrt:rebuild-and-run` | Rebuilds the pull request preview from the base preview first, then runs. Use it when diffs look like content drift |
| `vrt:approved` | Passes as approved by whoever added it. Add it after reviewing the diffs when every one is intended |

After a run, one comment on the pull request lists each failed page and links the run, whose artifacts include `vrt-summary.html` and the full Playwright report. The comment also names the development branch commit the base preview was built from, and lists pull requests merged since. If either preview was rebuilt during the run, by a push, the Rebuild button or the base preview's weekly refresh, the check reports that instead of differences: remove and re-add the label once the preview is ready.

A pass carries over to later commits: a new push doesn't re-run a passed check. Add the run label again to re-run it.

> **Important:** The base preview refreshes weekly, and a pull request preview merges the latest development branch when it builds. Changes merged since the base preview's last refresh can show up as diffs on unrelated pull requests. The comment lists those pull requests. `vrt:rebuild-and-run` fixes content drift, but not this.

> **Warning:** The check runs `tests/vrt/` and the scenario scripts from the pull request's own branch, with the repository's Tugboat token available. Whoever adds `vrt:run` or `vrt:rebuild-and-run` is trusting that pull request's changes to `tests/vrt/`. Review those changes first.

The check needs the repository secret `TUGBOAT_API_TOKEN` (Tugboat previews have no HTTP authentication), and runs in the Playwright Docker image whose version matches `tests/vrt/package-lock.json`.

## Fix a Failing Scenario

Look at the crop in `vrt-summary.html` first. Then match the symptom:

### Intended Change

The diff is exactly what the pull request meant to change. Add `vrt:approved`.

### Content Drift

Different news items, events, people or text on the two sides, often with a height change. On a pull request, the base preview's content changed after the preview was built: add `vrt:rebuild-and-run`. If the page shows content that changes on its own (an upcoming events list, a random highlight), mask it:

```yaml
- path: /events
  mask:
    - selector: .views-element-container .hb-card
      reason: Upcoming events change daily
```

### Stale Local Database

Most diffs on a local run are height changes. Your local copy of the site is older than the reference. Sync it and run again:

```bash
ddev drush drupal:sync --site=<SITENAME>
```

### Animation or Carousel

An element caught mid-movement, or a slider on a different slide. The determinism layer stops CSS animations and Swiper sliders. For anything else, wait for its final state or show its first state with an action:

```yaml
- path: /about
  actions:
    - waitFor: .my-widget.is-ready
```

### Lazy Image or Late Script

An image blank on one side, or a block laid out differently because a script hadn't finished. The determinism layer loads lazy images and waits for the page to settle. If a page still needs more time, wait for the element that finishes last:

```yaml
- path: /gallery
  waitFor: .hb-gallery img
```

### Embed

A video, map or social post renders differently in each environment. Mask it:

```yaml
- path: /contact
  mask:
    - selector: iframe[src*="google.com/maps"]
      reason: Map tiles differ between requests
```

### Date or Time

A date that differs between environments is real: either a bug or a content difference. Don't hide it unless the page shows the current date or time:

```yaml
- path: /
  hide:
    - selector: .current-date
      reason: Shows today's date
```

### Missing Page

The check reports a different HTTP status on each side, or one side is an error page. The page doesn't exist in one environment: fix the content, or remove the path from the scenario file.

### Rate Limiting or Failed Loads

The test errors with "request(s) failed while loading", "answered 502" (or 429, 503, 504) or "didn't load within 60 seconds". The server refused the page or requests it needed, three times. Run fewer tests at once with `VRT_WORKERS=1`, or wait and run again.

"Answered with a page Drupal didn't generate" means the host answered instead of the site, usually because a Tugboat preview was rebuilding. Run again once the preview is ready.

## Adoption Report

At the monthly retro, run:

```bash
tests/vrt/bin/label-report.sh <DAYS> <BRANCH>

# Example:
tests/vrt/bin/label-report.sh 30 12.x
```

It counts merged pull requests by VRT label and the minutes from each run to its approval. Warning signs: skips outnumbering runs, or approvals within a minute of a run.

## Maintain the Suite

- Run the suite's own tests with `npm run test:unit --prefix tests/vrt` and its type check with `npm run typecheck --prefix tests/vrt`. The pull request check runs both first.
- Upgrade Playwright with `npm install --prefix tests/vrt --save-exact @playwright/test@<VERSION>`. The pull request check picks the Docker image matching `package-lock.json`, so the two can't drift.
- `tests/vrt/import/diffy-to-vrt.ts` imported Diffy's scheduled projects into the `vrt.yml` files once. Run it again with `DIFFY_API_KEY` set to add pages added in Diffy since; it only adds paths that aren't there yet.
- Tugboat's own visual diffs (the `urls:` block in `.tugboat/config.yml`) and Diffy still run alongside this suite.
