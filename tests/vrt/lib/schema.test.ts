import { expect, test } from '@playwright/test';
import { scenariosForSite, validateScenarios } from './schema.ts';

test('accepts a valid file', () => {
  const { scenarios, errors } = validateScenarios(`
- path: /
- path: /
  label: mobile menu open
  viewports: [small]
  actions:
    - click: .hb-main-nav__toggle
    - delay: 250
- path: /news
  mask:
    - selector: .twitter-embed
      reason: third-party embed renders differently per environment
`, 'vrt.yml');
  expect(errors).toEqual([]);
  expect(scenarios).toHaveLength(3);
  expect(scenarios[2].source).toBe('vrt.yml:9');
});

test('rejects a mask without a reason', () => {
  const { errors } = validateScenarios('- path: /\n  mask:\n    - selector: .x\n', 'a.yml');
  expect(errors).toEqual(['a.yml:1: mask 1: "reason" is required, so the next person knows why it\'s hidden']);
});

test('rejects an unknown action key', () => {
  const { errors } = validateScenarios('- path: /\n  actions:\n    - clik: .x\n', 'a.yml');
  expect(errors[0]).toMatch(/^a\.yml:1: action 1 must have exactly one of/);
});

test('rejects a script path outside tests/vrt/scripts/', () => {
  const { errors } = validateScenarios('- path: /\n  script: ../../etc/passwd.js\n', 'a.yml');
  expect(errors).toEqual(['a.yml:1: "script" must be a .js path under tests/vrt/scripts/']);
});

test('reports every error with its file and line, not just the first', () => {
  const { errors } = validateScenarios(`
- path: /ok
- path: no-slash
- path: /x
  colour: red
- label: no path
`, 'docroot/sites/hs_colorful/vrt.yml');
  expect(errors).toEqual([
    'docroot/sites/hs_colorful/vrt.yml:3: "path" is required and must start with /',
    'docroot/sites/hs_colorful/vrt.yml:4: unknown key "colour"',
    'docroot/sites/hs_colorful/vrt.yml:6: "path" is required and must start with /',
  ]);
});

test('rejects duplicate scenarios without a label', () => {
  const { errors } = validateScenarios('- path: /\n- path: /\n', 'a.yml');
  expect(errors).toEqual(['a.yml:2: duplicate scenario /; add a "label" to tell them apart']);
});

test('reports YAML syntax errors with a line', () => {
  const { errors } = validateScenarios('- path: /\n  label: [unclosed\n', 'a.yml');
  expect(errors[0]).toMatch(/^a\.yml:\d+: /);
});

test('validates skip entries', () => {
  const { errors } = validateScenarios('- path: /\n  skip:\n    - env: staging\n', 'a.yml');
  expect(errors).toEqual([
    'a.yml:1: skip 1: "env" must be one of: local, dev, stage, prod, tugboat',
    'a.yml:1: skip 1: "reason" is required',
  ]);
});

test('a site scenario replaces the global one with the same path and label', () => {
  const global = validateScenarios('- path: /\n- path: /user/login\n', 'global.yml').scenarios;
  const own = validateScenarios('- path: /\n  remove:\n    - selector: .random\n      reason: Random\n', 'vrt.yml').scenarios;
  const result = scenariosForSite({ global, sites: new Map([['x', own]]) }, 'x');
  expect(result.map((s) => [s.path, s.source])).toEqual([['/user/login', 'global.yml:2'], ['/', 'vrt.yml:1']]);
});
