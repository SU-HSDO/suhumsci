/**
 * npm run vrt -- [--ref=<env>] [--test=<env>] [--site=<site>] [--page=<path>]
 *
 * Plans a run, then hands it to Playwright. Planning does everything that
 * needs the network or drush before any capture: validate scenario files,
 * resolve each environment's sites, skip sites missing from either side,
 * check local sites answer, and log in for auth: admin scenarios.
 */
import { spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, rmSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { parseArgs } from 'node:util';
import { request } from '@playwright/test';
import { login, type HttpCredentials } from '../lib/auth.ts';
import {
  acquiaUrl, ENV_HELP, localUrl, parseEnv, readAliases, scope, sitesWithScenarios, VRT_ROOT,
  type EnvSpec, type Skipped,
} from '../lib/env.ts';
import { loadScenarios, ScenarioError, scenarioName, viewportsFor, type Scenario } from '../lib/schema.ts';
import { findPreview, previewSites, type Preview } from '../lib/tugboat.ts';

const HELP = `Usage: npm run vrt -- [options] [-- <playwright options>]

Compares every in-scope page between two environments, captured by the same
browser in the same run.

Options:
  --ref=<env>    Reference environment (default: prod)
  --test=<env>   Environment under test (default: local)
  --site=<site>  Only this site (its docroot/sites/ directory name, e.g. hs_colorful); repeatable
  --page=<path>  Only scenarios with this path (e.g. /default-views/people); repeatable
  --list         Print the plan without capturing
  --help         Show this help

Environments:
  ${ENV_HELP.join('\n  ')}

A site is in scope when it has docroot/sites/<site>/vrt.yml and exists in both
environments. Global pages (tests/vrt/global.yml) run on every in-scope site.

Settings (environment variables, or tests/vrt/.env):
  VRT_LOCAL_URL       Local URL template (default https://{site}.ddev.site)
  VRT_HTTP_USER       HTTP auth for dev and stage
  VRT_HTTP_PASSWORD
  TUGBOAT_API_TOKEN   For tugboat:* environments
  VRT_DRUSH           drush command for logins (default: ddev drush, else vendor/bin/drush)
  VRT_WORKERS         Parallel tests (default 4; 2 when a side is Tugboat)
  VRT_ALLOW_PROD_LOGIN=1  Run auth: admin scenarios on prod (skipped by default)

Exit code is non-zero when any page differs. See docs/VisualRegressionTesting.md.`;

export interface PlanSide {
  env: string;
  httpAuth: boolean;
  local: boolean;
}

export interface PlanItem {
  site: string;
  scenario: Scenario;
  viewport: string;
  refUrl: string;
  testUrl: string;
  refState?: string;
  testState?: string;
}

export interface Plan {
  ref: PlanSide;
  test: PlanSide;
  items: PlanItem[];
  skipped: Skipped[];
}

function fail(message: string): never {
  console.error(`\nvrt: ${message}`);
  process.exit(2);
}

function httpCredentials(): HttpCredentials | undefined {
  const { VRT_HTTP_USER: username, VRT_HTTP_PASSWORD: password } = process.env;
  return username && password ? { username, password } : undefined;
}

async function sitesFor(env: EnvSpec, aliases: ReturnType<typeof readAliases>): Promise<{ sites: Map<string, string>; preview?: Preview }> {
  const sites = new Map<string, string>();
  if (env.kind === 'tugboat') {
    const preview = await findPreview(env.preview);
    return { sites: previewSites(preview), preview };
  }
  for (const [site, entry] of aliases) {
    const url = env.kind === 'local' ? localUrl(site) : acquiaUrl(entry, env.name);
    if (url) {
      sites.set(site, url);
    }
  }
  return { sites };
}

/** A local site that doesn't answer, or answers with the installer, is skipped with the fix. */
async function checkLocal(site: string, url: string): Promise<string | null> {
  const context = await request.newContext({ ignoreHTTPSErrors: true });
  try {
    const response = await context.get(`${url}/`, { timeout: 30000, maxRedirects: 5 });
    if (/install\.php/.test(response.url())) {
      return `local site not installed at ${url} (sync it: ddev drush drupal:sync --site=${site})`;
    }
    if (response.status() >= 500) {
      return `local site at ${url} answered ${response.status()} (sync it: ddev drush drupal:sync --site=${site})`;
    }
    return null;
  }
  catch (error) {
    return `local site unreachable at ${url}: ${(error as Error).message.split('\n')[0]} (is DDEV running? Or set VRT_LOCAL_URL)`;
  }
  finally {
    await context.dispose();
  }
}

async function main(): Promise<void> {
  const envFile = join(VRT_ROOT, '.env');
  if (existsSync(envFile)) {
    process.loadEnvFile(envFile);
  }
  const { values, positionals } = parseArgs({
    allowPositionals: true,
    options: {
      ref: { type: 'string', default: 'prod' },
      test: { type: 'string', default: 'local' },
      site: { type: 'string', multiple: true },
      page: { type: 'string', multiple: true },
      list: { type: 'boolean', default: false },
      help: { type: 'boolean', default: false },
    },
  });
  if (values.help) {
    console.log(HELP);
    return;
  }

  let ref: EnvSpec;
  let test: EnvSpec;
  try {
    ref = parseEnv(values.ref);
    test = parseEnv(values.test);
  }
  catch (error) {
    fail((error as Error).message);
  }

  // Validate every scenario file up front, not only the sites in scope.
  const withScenarios = sitesWithScenarios();
  let scenarios: ReturnType<typeof loadScenarios>;
  try {
    scenarios = loadScenarios(withScenarios);
  }
  catch (error) {
    fail(error instanceof ScenarioError ? error.message : String(error));
  }

  const aliases = readAliases();
  const [refSide, testSide] = await Promise.all([sitesFor(ref, aliases), sitesFor(test, aliases)]).catch((error) => fail(error.message));
  const { sites, skipped } = scope(withScenarios, refSide.sites, testSide.sites, ref.name, test.name, values.site);

  const credentials = httpCredentials();
  const needsHttpAuth = (env: EnvSpec) => env.kind === 'acquia' && env.name !== 'prod';
  if ((needsHttpAuth(ref) || needsHttpAuth(test)) && !credentials) {
    fail(
      'dev and stage need HTTP authentication, and VRT_HTTP_USER / VRT_HTTP_PASSWORD are not set.\n'
      + 'Fix: put them in tests/vrt/.env (gitignored). They are the Shield username and password stored in the\n'
      + 'hs_shield_key key; read them with: ddev drush @hs_colorful.stage key:value-get hs_shield_key',
    );
  }

  const inScope: string[] = [];
  for (const site of sites) {
    let reason: string | null = null;
    if (ref.kind === 'local') {
      reason = await checkLocal(site, refSide.sites.get(site)!);
    }
    if (!reason && test.kind === 'local') {
      reason = await checkLocal(site, testSide.sites.get(site)!);
    }
    if (reason) {
      skipped.push({ site, reason });
    }
    else {
      inScope.push(site);
    }
  }

  const items: PlanItem[] = [];
  const states = new Map<string, string>();
  const allowProdLogin = process.env.VRT_ALLOW_PROD_LOGIN === '1';
  for (const site of inScope) {
    const siteScenarios = [...scenarios.global, ...(scenarios.sites.get(site) ?? [])]
      .filter((scenario) => !values.page || values.page.includes(scenario.path));
    for (const scenario of siteScenarios) {
      const item = {
        site,
        scenario,
        refUrl: refSide.sites.get(site)! + scenario.path,
        testUrl: testSide.sites.get(site)! + scenario.path,
      };
      const extra: Pick<PlanItem, 'refState' | 'testState'> = {};
      if (scenario.auth) {
        if (!allowProdLogin && (ref.name === 'prod' || test.name === 'prod')) {
          skipped.push({ site, reason: `${scenarioName(scenario)}: logged-in scenarios don't run on prod (set VRT_ALLOW_PROD_LOGIN=1)` });
          continue;
        }
        try {
          for (const [env, side, key] of [[ref, refSide, 'refState'], [test, testSide, 'testState']] as const) {
            const id = `${site}|${env.name}`;
            if (!states.has(id) && !values.list) {
              states.set(id, await login(site, env, side.sites.get(site)!, needsHttpAuth(env) ? credentials : undefined, side.preview));
            }
            extra[key] = states.get(id);
          }
        }
        catch (error) {
          fail((error as Error).message);
        }
      }
      for (const viewport of viewportsFor(scenario)) {
        items.push({ ...item, ...extra, viewport });
      }
    }
  }

  const plan: Plan = {
    ref: { env: ref.name, httpAuth: needsHttpAuth(ref), local: ref.kind === 'local' },
    test: { env: test.name, httpAuth: needsHttpAuth(test), local: test.kind === 'local' },
    items,
    skipped,
  };
  const outDir = join(VRT_ROOT, 'output');
  mkdirSync(outDir, { recursive: true });
  // One plan per run, so starting another run can't change this one's tests.
  const planFile = join(outDir, `plan-${process.pid}.json`);
  writeFileSync(planFile, JSON.stringify(plan, null, 2));

  console.log(`vrt: ${ref.name} (reference) vs ${test.name} (test)`);
  console.log(`vrt: ${inScope.length} site(s), ${items.length} capture(s)${inScope.length ? `: ${inScope.join(', ')}` : ''}`);
  const byReason = new Map<string, string[]>();
  for (const { site, reason } of skipped) {
    byReason.set(reason, [...(byReason.get(reason) ?? []), site]);
  }
  for (const [reason, skippedSites] of byReason) {
    console.log(`vrt: skipped ${[...new Set(skippedSites)].join(', ')}: ${reason}`);
  }
  if (values.list) {
    for (const item of items) {
      console.log(`  ${item.site} ${scenarioName(item.scenario)} @${item.viewport}`);
    }
    rmSync(planFile, { force: true });
    return;
  }
  if (items.length === 0) {
    fail('nothing to compare. Check --site, --page, and the skipped sites above.');
  }

  const result = spawnSync('npx', ['playwright', 'test', '--config', join(VRT_ROOT, 'playwright.config.ts'), ...positionals], {
    cwd: VRT_ROOT,
    stdio: 'inherit',
    // Tugboat rate-limits preview URLs, so runs against previews use fewer workers.
    env: {
      ...process.env,
      VRT_PLAN: planFile,
      VRT_WORKERS: process.env.VRT_WORKERS || (ref.kind === 'tugboat' || test.kind === 'tugboat' ? '2' : '4'),
    },
  });
  rmSync(planFile, { force: true });
  process.exit(result.status ?? 1);
}

await main();
