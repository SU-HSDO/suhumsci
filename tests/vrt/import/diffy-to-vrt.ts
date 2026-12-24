/**
 * One-off: imports every Diffy project's pages into docroot/sites/<site>/vrt.yml.
 *
 * DIFFY_API_KEY=<KEY> node tests/vrt/import/diffy-to-vrt.ts [--dry-run]
 *
 * Maps each project's production URL to a site directory the way
 * docroot/sites/sites.php does, adds the project's paths that the site's
 * vrt.yml (and global.yml) doesn't already have, and lists projects it
 * couldn't map. Manual (unscheduled) projects are skipped. Diffy's custom CSS or JS for a project is reported, not
 * imported: port it by hand as a scenario action or script.
 */
import { existsSync, readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { parse } from 'yaml';
import { REPO_ROOT, siteToHostname } from '../lib/env.ts';

const API = 'https://app.diffy.website/api';
const dryRun = process.argv.includes('--dry-run');

interface Project {
  id: number;
  name: string;
  production: string;
  schedule?: string;
  uris?: string[];
  advanced?: { psScreenshotCssCode?: string; psScreenshotJsCode?: unknown[] };
}

async function diffy<T>(path: string, token: string): Promise<T> {
  const response = await fetch(`${API}${path}`, { headers: { Authorization: `Bearer ${token}` } });
  if (!response.ok) {
    throw new Error(`Diffy API ${path}: ${response.status}`);
  }
  return (await response.json()) as T;
}

/** Hostname -> site directory, following docroot/sites/sites.php. */
function hostMap(): Map<string, string> {
  const map = new Map<string, string>();
  const sitesDir = join(REPO_ROOT, 'docroot/sites');
  for (const dir of readdirSync(sitesDir)) {
    if (!existsSync(join(sitesDir, dir, 'settings.php'))) {
      continue;
    }
    const name = siteToHostname(dir === 'default' ? 'swshumsci' : dir);
    const [first, ...rest] = name.split('.');
    map.set(`${name}.stanford.edu`, dir);
    for (const env of ['-dev', '-stage', '-prod']) {
      map.set(`${[first + env, ...rest].join('.')}.stanford.edu`, dir);
    }
  }
  // The manual mappings at the end of sites.php.
  map.set('iranian-studies.stanford.edu', 'iranianstudies');
  map.set('hsweb-referencecolorful.stanford.edu', 'hsweb_userguide');
  // Production domains that follow neither rule, and a Diffy project whose
  // URL has a typo (hs-fcp for hs-fps).
  map.set('jrbp.stanford.edu', 'jrbp2025');
  map.set('hs-fcp.stanford.edu', 'hs_fps');
  // Some sites' production domains differ from their directory; the drush alias has them.
  for (const file of readdirSync(join(REPO_ROOT, 'drush/sites'))) {
    const site = file.replace(/\.site\.yml$/, '');
    const uri = parse(readFileSync(join(REPO_ROOT, 'drush/sites', file), 'utf8'))?.prod?.uri;
    if (uri) {
      map.set(String(uri).replace(/^https?:\/\//, '').replace(/\/$/, ''), site);
    }
  }
  return map;
}

async function main(): Promise<void> {
  const key = process.env.DIFFY_API_KEY;
  if (!key) {
    throw new Error('Set DIFFY_API_KEY (Diffy > your profile > API keys).');
  }
  const auth = await fetch(`${API}/auth/key`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ key }),
  });
  const { token } = (await auth.json()) as { token: string };
  const { projects } = await diffy<{ projects: Project[] }>('/projects', token);
  const hosts = hostMap();
  const globalPaths = new Set((parse(readFileSync(join(REPO_ROOT, 'tests/vrt/global.yml'), 'utf8')) ?? []).map((s: { path: string }) => s.path));
  const unmapped: string[] = [];

  const manual: string[] = [];
  for (const summary of projects) {
    // Only the scheduled pre-release runs are Diffy's dev/test coverage;
    // manual projects are one-off comparisons.
    if (summary.schedule === 'Manual') {
      manual.push(summary.name);
      continue;
    }
    const project = await diffy<Project>(`/projects/${summary.id}`, token);
    const host = new URL(project.production).hostname;
    const site = hosts.get(host);
    if (!site) {
      unmapped.push(`${project.name} (${project.production})`);
      continue;
    }
    const file = join(REPO_ROOT, 'docroot/sites', site, 'vrt.yml');
    const existing = existsSync(file) ? readFileSync(file, 'utf8') : '';
    const have = new Set([...globalPaths, ...((parse(existing) ?? []) as { path: string }[]).map((s) => s.path)]);
    const add = (project.uris ?? []).map((uri) => (uri.startsWith('/') ? uri : `/${uri}`)).filter((uri) => !have.has(uri));
    const custom = [
      project.advanced?.psScreenshotCssCode?.trim() ? 'custom CSS' : '',
      project.advanced?.psScreenshotJsCode?.length ? 'custom JS' : '',
    ].filter(Boolean).join(' and ');
    console.log(`${site}: ${add.length} new path(s) from Diffy project "${project.name}"${custom ? `; Diffy also applied ${custom}, port it by hand` : ''}`);
    // A site whose Diffy pages are all in global.yml still needs a vrt.yml,
    // or it isn't in scope.
    if ((add.length === 0 && existing) || dryRun) {
      continue;
    }
    const header = existing
      ? `\n# Pages from Diffy project "${project.name}".\n`
      : `# Pages tested on this site. See docs/VisualRegressionTesting.md.\n# Imported from Diffy project "${project.name}".\n`;
    const yamlPath = (path: string) => (/[:#?&*!|>'"%@`{}[\],\s]/.test(path) ? JSON.stringify(path) : path);
    const body = add.length ? add.map((path) => `- path: ${yamlPath(path)}\n`).join('') : '# Every page Diffy tested here is in tests/vrt/global.yml.\n';
    writeFileSync(file, `${existing}${header}${body}`);
  }
  if (manual.length) {
    console.log(`\nSkipped manual (unscheduled) Diffy projects: ${manual.join(', ')}`);
  }
  if (unmapped.length) {
    console.log(`\nNo site directory for these Diffy projects; add their pages by hand:\n  ${unmapped.join('\n  ')}`);
  }
}

await main();
