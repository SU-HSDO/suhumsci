import { mkdirSync, mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { expect, test } from '@playwright/test';
import {
  acquiaUrl, localUrl, parseEnv, readTugboatSites, scope, siteToHostname, siteToTugboatAlias,
  sitesWithScenarios, tugboatAliasToSite, tugboatUrlsToSites,
} from './env.ts';

test('maps Tugboat aliases to site directories and back', () => {
  expect(tugboatAliasToSite('hs-colorful')).toBe('hs_colorful');
  expect(tugboatAliasToSite('it-humsci2026')).toBe('it_humsci2026');
  expect(siteToTugboatAlias('hs_traditional')).toBe('hs-traditional');
});

test('builds local URLs with the DDEV rule, including double underscores', () => {
  expect(siteToHostname('hs_traditional')).toBe('hs-traditional');
  expect(siteToHostname('gavin_wright__humsci')).toBe('gavin-wright.humsci');
  expect(siteToHostname('default')).toBe('suhumsci');
  expect(localUrl('gavin_wright__humsci', 'https://{site}.ddev.site')).toBe('https://gavin-wright.humsci.ddev.site');
  expect(localUrl('hs_colorful', 'http://{site}.suhumsci.loc/')).toBe('http://hs-colorful.suhumsci.loc');
});

test('parses environment names', () => {
  expect(parseEnv('local')).toEqual({ kind: 'local', name: 'local' });
  expect(parseEnv('stage')).toEqual({ kind: 'acquia', name: 'stage' });
  expect(parseEnv('tugboat:pr-2468')).toMatchObject({ kind: 'tugboat', preview: 'pr-2468' });
  expect(parseEnv('tugboat:6a0f640cf15c56e310accd82')).toMatchObject({ preview: '6a0f640cf15c56e310accd82' });
  expect(() => parseEnv('staging')).toThrow(/Unknown environment "staging"/);
});

test('reads Acquia URIs from alias entries', () => {
  const entry = { prod: { uri: 'hs-colorful-prod.stanford.edu' }, local: { uri: 'hs-colorful' } };
  expect(acquiaUrl(entry, 'prod')).toBe('https://hs-colorful-prod.stanford.edu');
  expect(acquiaUrl(entry, 'dev')).toBeUndefined();
});

test('maps Tugboat preview URLs to sites', () => {
  const sites = tugboatUrlsToSites([
    'https://12-x-abc123.tugboatqa.com',
    'https://hs-colorful-abc123.tugboatqa.com',
    'https://it-humsci2026-abc123.tugboatqa.com/',
  ]);
  expect([...sites]).toEqual([
    ['hs_colorful', 'https://hs-colorful-abc123.tugboatqa.com'],
    ['it_humsci2026', 'https://it-humsci2026-abc123.tugboatqa.com'],
  ]);
});

test('reads the Tugboat site list from the aliases: block', () => {
  const root = mkdtempSync(join(tmpdir(), 'vrt-'));
  mkdirSync(join(root, '.tugboat'));
  writeFileSync(join(root, '.tugboat/config.yml'), 'services:\n  web:\n    default: true\n    aliases:\n      - hs-colorful\n      - west\n  mysql:\n    image: x\n');
  expect(readTugboatSites(root)).toEqual(['hs_colorful', 'west']);
});

test('skips a site missing from one environment instead of failing it', () => {
  const ref = new Map([['hs_colorful', 'a'], ['west', 'b']]);
  const testSites = new Map([['hs_colorful', 'c']]);
  expect(scope(['hs_colorful', 'west'], ref, testSites, 'prod', 'tugboat:base')).toEqual({
    sites: ['hs_colorful'],
    skipped: [{ site: 'west', reason: 'not present in tugboat:base' }],
  });
});

test('excludes a site without vrt.yml', () => {
  const root = mkdtempSync(join(tmpdir(), 'vrt-'));
  mkdirSync(join(root, 'docroot/sites/hs_colorful'), { recursive: true });
  mkdirSync(join(root, 'docroot/sites/history'), { recursive: true });
  writeFileSync(join(root, 'docroot/sites/hs_colorful/vrt.yml'), '- path: /\n');
  expect(sitesWithScenarios(root)).toEqual(['hs_colorful']);
  const all = new Map([['hs_colorful', 'a'], ['history', 'b']]);
  expect(scope(['hs_colorful'], all, all, 'prod', 'local', ['history']).skipped).toEqual([
    { site: 'history', reason: 'no docroot/sites/history/vrt.yml' },
  ]);
});
