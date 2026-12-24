/**
 * Environments and the site registry.
 *
 * The drush aliases in drush/sites/*.site.yml are the site registry: each
 * gives a site's URI per Acquia environment. Tugboat previews build the sites
 * listed in the aliases: block of .tugboat/config.yml. Local URLs follow the
 * DDEV rule in .ddev/DDEV-README.md unless VRT_LOCAL_URL overrides it.
 */
import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parse } from 'yaml';

export const REPO_ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '../../..');
export const VRT_ROOT = join(REPO_ROOT, 'tests/vrt');

export const ACQUIA_ENVS = ['dev', 'stage', 'prod'] as const;
export type AcquiaEnv = (typeof ACQUIA_ENVS)[number];

export type EnvSpec =
  | { kind: 'local'; name: 'local' }
  | { kind: 'acquia'; name: AcquiaEnv }
  | { kind: 'tugboat'; name: string; preview: string };

export const ENV_HELP = [
  'local            this machine (DDEV by default; see VRT_LOCAL_URL)',
  'dev, stage, prod Acquia environments',
  'tugboat:base     the Tugboat base preview',
  'tugboat:pr-<N>   the Tugboat preview for pull request N',
  'tugboat:<ID>     a Tugboat preview by ID',
];

export function parseEnv(value: string): EnvSpec {
  if (value === 'local') {
    return { kind: 'local', name: 'local' };
  }
  if ((ACQUIA_ENVS as readonly string[]).includes(value)) {
    return { kind: 'acquia', name: value as AcquiaEnv };
  }
  const match = /^tugboat:(base|pr-\d+|[0-9a-f]{24})$/.exec(value);
  if (match) {
    return { kind: 'tugboat', name: value, preview: match[1] };
  }
  throw new Error(`Unknown environment "${value}". Use one of:\n  ${ENV_HELP.join('\n  ')}`);
}

/** hs_colorful -> hs-colorful, gavin_wright__humsci -> gavin-wright.humsci */
export function siteToHostname(site: string): string {
  if (site === 'default') {
    return 'suhumsci';
  }
  return site.replace(/__/g, '.').replace(/_/g, '-');
}

/** Tugboat aliases are hyphenated; .tugboat/config.yml converts them with sed s/-/_/g. */
export function tugboatAliasToSite(alias: string): string {
  return alias.replace(/-/g, '_');
}

export function siteToTugboatAlias(site: string): string {
  return site.replace(/_/g, '-');
}

/** VRT_LOCAL_URL is a template such as http://{site}.suhumsci.loc; {site} is the hostname form. */
export function localUrl(site: string, template = process.env.VRT_LOCAL_URL || 'https://{site}.ddev.site'): string {
  return template.replace('{site}', siteToHostname(site)).replace(/\/$/, '');
}

export interface AliasEntry {
  uri?: string;
}

/** Reads drush/sites/*.site.yml into site -> environment -> alias entry. */
export function readAliases(root = REPO_ROOT): Map<string, Record<string, AliasEntry>> {
  const dir = join(root, 'drush/sites');
  const aliases = new Map<string, Record<string, AliasEntry>>();
  for (const file of readdirSync(dir)) {
    const match = /^(.+)\.site\.yml$/.exec(file);
    if (match) {
      aliases.set(match[1], parse(readFileSync(join(dir, file), 'utf8')) ?? {});
    }
  }
  return aliases;
}

export function acquiaUrl(entry: Record<string, AliasEntry> | undefined, env: AcquiaEnv): string | undefined {
  const uri = entry?.[env]?.uri;
  if (!uri) {
    return undefined;
  }
  return (/^https?:\/\//.test(uri) ? uri : `https://${uri}`).replace(/\/$/, '');
}

/** Sites a Tugboat preview builds, from the aliases: block of the default service. */
export function readTugboatSites(root = REPO_ROOT): string[] {
  const config = parse(readFileSync(join(root, '.tugboat/config.yml'), 'utf8'));
  for (const service of Object.values<{ default?: boolean; aliases?: string[] }>(config.services ?? {})) {
    if (service.default) {
      return (service.aliases ?? []).map(tugboatAliasToSite);
    }
  }
  return [];
}

/**
 * Maps a Tugboat preview's URLs to sites. Each alias URL is
 * https://<alias>-<token>.tugboatqa.com; the first URL is the default
 * service's own URL, whose last hyphenated segment is the token.
 */
export function tugboatUrlsToSites(urls: string[]): Map<string, string> {
  const sites = new Map<string, string>();
  if (urls.length === 0) {
    return sites;
  }
  const token = new URL(urls[0]).hostname.split('.')[0].split('-').pop();
  for (const url of urls.slice(1)) {
    const label = new URL(url).hostname.split('.')[0];
    if (token && label.endsWith(`-${token}`)) {
      sites.set(tugboatAliasToSite(label.slice(0, -token.length - 1)), url.replace(/\/$/, ''));
    }
  }
  return sites;
}

/** Sites with a docroot/sites/<site>/vrt.yml. */
export function sitesWithScenarios(root = REPO_ROOT): string[] {
  const dir = join(root, 'docroot/sites');
  return readdirSync(dir, { withFileTypes: true })
    .filter((entry) => entry.isDirectory() && existsSync(join(dir, entry.name, 'vrt.yml')))
    .map((entry) => entry.name)
    .sort();
}

export interface Skipped {
  site: string;
  reason: string;
}

/**
 * A site is in scope when it has a vrt.yml and exists in both environments.
 * A site missing from either environment is skipped with a reason, never failed.
 */
export function scope(
  withScenarios: string[],
  refSites: Map<string, string>,
  testSites: Map<string, string>,
  refName: string,
  testName: string,
  only?: string[],
): { sites: string[]; skipped: Skipped[] } {
  const sites: string[] = [];
  const skipped: Skipped[] = [];
  const candidates = only?.length ? only : withScenarios;
  for (const site of candidates) {
    if (!withScenarios.includes(site)) {
      skipped.push({ site, reason: `no docroot/sites/${site}/vrt.yml` });
    }
    else if (!refSites.has(site)) {
      skipped.push({ site, reason: `not present in ${refName}` });
    }
    else if (!testSites.has(site)) {
      skipped.push({ site, reason: `not present in ${testName}` });
    }
    else {
      sites.push(site);
    }
  }
  return { sites, skipped };
}
