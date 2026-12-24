/**
 * Loads and validates scenario files: tests/vrt/global.yml and every
 * docroot/sites/<site>/vrt.yml. Every error is collected with its file and
 * line so one run lists them all.
 */
import { existsSync, readFileSync } from 'node:fs';
import { join, relative, resolve } from 'node:path';
import { isMap, isSeq, LineCounter, parseDocument, type Node } from 'yaml';
import { REPO_ROOT, VRT_ROOT } from './env.ts';

export const VIEWPORTS = {
  small: { width: 576, height: 900 },
  medium: { width: 768, height: 900 },
  large: { width: 1200, height: 900 },
  xlarge: { width: 1920, height: 900 },
} as const;
export type ViewportName = keyof typeof VIEWPORTS;
export const DEFAULT_VIEWPORTS: ViewportName[] = ['small', 'large'];

export interface Selector {
  selector: string;
  reason: string;
}

export type Action =
  | { click: string }
  | { hover: string }
  | { scrollTo: string }
  | { waitFor: string }
  | { press: string }
  | { delay: number }
  | { swapClass: { selector: string; remove: string; add: string } };

export interface Scenario {
  path: string;
  label?: string;
  auth?: 'admin';
  viewports?: ViewportName[] | 'all';
  waitFor?: string;
  actions?: Action[];
  hide?: Selector[];
  mask?: Selector[];
  remove?: Selector[];
  script?: string;
  skip?: { env: string; reason: string }[];
  /** Where the scenario came from, for error messages and reports. */
  source: string;
}

const SCENARIO_KEYS = ['path', 'label', 'auth', 'viewports', 'waitFor', 'actions', 'hide', 'mask', 'remove', 'script', 'skip'];
const SKIP_ENVS = ['local', 'dev', 'stage', 'prod', 'tugboat'];
const ACTION_KEYS = ['click', 'hover', 'scrollTo', 'waitFor', 'press', 'delay', 'swapClass'];
const SCRIPTS_DIR = join(VRT_ROOT, 'scripts');

export class ScenarioError extends Error {
  errors: string[];

  constructor(errors: string[]) {
    super(`${errors.length} scenario error(s):\n  ${errors.join('\n  ')}\nFix: correct each file and line above. Scenario keys: ${SCENARIO_KEYS.join(', ')}. Actions: ${ACTION_KEYS.join(', ')}.`);
    this.errors = errors;
  }
}

export function scenarioName(scenario: Pick<Scenario, 'path' | 'label'>): string {
  return scenario.label ? `${scenario.path} [${scenario.label}]` : scenario.path;
}

/** Validates one YAML document's text. Returns scenarios and errors; never throws on bad content. */
export function validateScenarios(text: string, file: string): { scenarios: Scenario[]; errors: string[] } {
  const lines = new LineCounter();
  const doc = parseDocument(text, { lineCounter: lines, prettyErrors: false });
  const errors: string[] = [];
  const at = (node: Node | null | undefined) => `${file}:${node?.range ? lines.linePos(node.range[0]).line : 1}`;

  for (const error of doc.errors) {
    errors.push(`${file}:${error.linePos?.[0].line ?? 1}: ${error.message.split('\n')[0]}`);
  }
  if (errors.length) {
    return { scenarios: [], errors };
  }
  if (doc.contents === null) {
    return { scenarios: [], errors: [] };
  }
  if (!isSeq(doc.contents)) {
    return { scenarios: [], errors: [`${at(doc.contents)}: the file must be a list of scenarios`] };
  }

  const scenarios: Scenario[] = [];
  const seen = new Set<string>();
  for (const item of doc.contents.items as Node[]) {
    const where = at(item);
    if (!isMap(item)) {
      errors.push(`${where}: each scenario must be a mapping with at least "path"`);
      continue;
    }
    const value = item.toJSON() as Record<string, unknown>;
    const fail = (message: string) => errors.push(`${where}: ${message}`);

    for (const key of Object.keys(value)) {
      if (!SCENARIO_KEYS.includes(key)) {
        fail(`unknown key "${key}"`);
      }
    }
    if (typeof value.path !== 'string' || !value.path.startsWith('/')) {
      fail('"path" is required and must start with /');
    }
    if (value.label !== undefined && typeof value.label !== 'string') {
      fail('"label" must be a string');
    }
    if (value.auth !== undefined && value.auth !== 'admin') {
      fail('"auth" must be "admin"');
    }
    if (value.viewports !== undefined && value.viewports !== 'all') {
      if (!Array.isArray(value.viewports) || value.viewports.length === 0
        || value.viewports.some((name) => !(name in VIEWPORTS))) {
        fail(`"viewports" must be "all" or a list of: ${Object.keys(VIEWPORTS).join(', ')}`);
      }
    }
    if (value.waitFor !== undefined && typeof value.waitFor !== 'string') {
      fail('"waitFor" must be a CSS selector');
    }
    if (value.actions !== undefined) {
      if (!Array.isArray(value.actions)) {
        fail('"actions" must be a list');
      }
      else {
        value.actions.forEach((action, index) => {
          const keys = action && typeof action === 'object' ? Object.keys(action) : [];
          if (keys.length !== 1 || !ACTION_KEYS.includes(keys[0])) {
            fail(`action ${index + 1} must have exactly one of: ${ACTION_KEYS.join(', ')}`);
            return;
          }
          const [key] = keys;
          const arg = (action as Record<string, unknown>)[key];
          if (key === 'delay' && (typeof arg !== 'number' || arg < 0 || arg > 10000)) {
            fail(`action ${index + 1}: "delay" must be milliseconds between 0 and 10000`);
          }
          else if (key === 'swapClass') {
            const swap = arg as Record<string, unknown> | null;
            if (!swap || typeof swap.selector !== 'string' || typeof swap.remove !== 'string' || typeof swap.add !== 'string') {
              fail(`action ${index + 1}: "swapClass" needs selector, remove and add`);
            }
          }
          else if (key !== 'delay' && key !== 'swapClass' && typeof arg !== 'string') {
            fail(`action ${index + 1}: "${key}" must be a string`);
          }
        });
      }
    }
    for (const key of ['hide', 'mask', 'remove'] as const) {
      if (value[key] === undefined) {
        continue;
      }
      if (!Array.isArray(value[key])) {
        fail(`"${key}" must be a list of { selector, reason }`);
        continue;
      }
      (value[key] as Record<string, unknown>[]).forEach((entry, index) => {
        if (!entry || typeof entry.selector !== 'string') {
          fail(`${key} ${index + 1}: "selector" is required`);
        }
        if (!entry || typeof entry.reason !== 'string' || entry.reason.trim() === '') {
          fail(`${key} ${index + 1}: "reason" is required, so the next person knows why it's hidden`);
        }
      });
    }
    if (value.skip !== undefined) {
      if (!Array.isArray(value.skip)) {
        fail('"skip" must be a list of { env, reason }');
      }
      else {
        (value.skip as Record<string, unknown>[]).forEach((entry, index) => {
          if (!entry || !SKIP_ENVS.includes(entry.env as string)) {
            fail(`skip ${index + 1}: "env" must be one of: ${SKIP_ENVS.join(', ')}`);
          }
          if (!entry || typeof entry.reason !== 'string' || entry.reason.trim() === '') {
            fail(`skip ${index + 1}: "reason" is required`);
          }
        });
      }
    }
    if (value.script !== undefined) {
      const script = typeof value.script === 'string' ? resolve(SCRIPTS_DIR, value.script) : '';
      if (!script || relative(SCRIPTS_DIR, script).startsWith('..') || !script.endsWith('.js')) {
        fail('"script" must be a .js path under tests/vrt/scripts/');
      }
      else if (!existsSync(script)) {
        fail(`"script" file not found: tests/vrt/scripts/${value.script}`);
      }
    }
    if (typeof value.path === 'string') {
      const name = scenarioName(value as { path: string; label?: string });
      if (seen.has(name)) {
        fail(`duplicate scenario ${name}; add a "label" to tell them apart`);
      }
      seen.add(name);
    }
    scenarios.push({ ...(value as Omit<Scenario, 'source'>), source: where });
  }
  return { scenarios, errors };
}

export interface ScenarioSet {
  global: Scenario[];
  sites: Map<string, Scenario[]>;
}

/** Loads global.yml and the vrt.yml of each site given. Throws ScenarioError listing every problem. */
export function loadScenarios(sites: string[], root = REPO_ROOT): ScenarioSet {
  const errors: string[] = [];
  const read = (path: string) => {
    const result = validateScenarios(readFileSync(path, 'utf8'), relative(root, path));
    errors.push(...result.errors);
    return result.scenarios;
  };
  const global = read(join(root, 'tests/vrt/global.yml'));
  const bySite = new Map<string, Scenario[]>();
  for (const site of sites) {
    bySite.set(site, read(join(root, 'docroot/sites', site, 'vrt.yml')));
  }
  if (errors.length) {
    throw new ScenarioError(errors);
  }
  return { global, sites: bySite };
}

export function viewportsFor(scenario: Scenario): ViewportName[] {
  if (scenario.viewports === 'all') {
    return Object.keys(VIEWPORTS) as ViewportName[];
  }
  return scenario.viewports ?? DEFAULT_VIEWPORTS;
}

/** The skip entry that applies when either side is in the given environments, if any. */
export function skipFor(scenario: Scenario, envs: string[]): { env: string; reason: string } | undefined {
  return scenario.skip?.find((entry) => envs.includes(entry.env));
}

/**
 * A site's scenarios plus the global ones it doesn't replace. A site scenario
 * with the same path and label as a global one replaces it on that site.
 */
export function scenariosForSite(set: ScenarioSet, site: string): Scenario[] {
  const own = set.sites.get(site) ?? [];
  const names = new Set(own.map(scenarioName));
  return [...set.global.filter((scenario) => !names.has(scenarioName(scenario))), ...own];
}
