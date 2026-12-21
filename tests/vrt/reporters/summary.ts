/**
 * Writes output/vrt-summary.html (one self-contained page: a crop around each
 * diff and a thumbnail of the whole page, for the first MAX_FAILURES failures)
 * and output/results.json (for the pull request comment).
 */
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import type { FullResult, Reporter, TestCase, TestResult } from '@playwright/test/reporter';
import type { Plan } from '../bin/vrt.ts';

const MAX_FAILURES = 30;
const DOC_URL = 'https://github.com/SU-HSDO/suhumsci/blob/12.x/docs/VisualRegressionTesting.md';
const OUT = join(import.meta.dirname, '..', 'output');

interface Failure {
  title: string;
  site?: string;
  scenario?: string;
  viewport?: string;
  refUrl?: string;
  testUrl?: string;
  diffPixels?: number;
  percent?: number;
  refSize?: [number, number];
  testSize?: [number, number];
  sizeChanged?: boolean;
  refStatus?: number;
  testStatus?: number;
  error?: string;
  crops?: { ref?: string; test?: string; diff?: string };
  thumbnail?: string;
}

const escape = (text: string) => text.replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]!);

function attachment(result: TestResult, name: string): Buffer | undefined {
  const found = result.attachments.find((a) => a.name === name);
  if (!found) {
    return undefined;
  }
  return found.body ?? (found.path ? readFileSync(found.path) : undefined);
}

export default class SummaryReporter implements Reporter {
  failures: Failure[] = [];
  passed = 0;

  onTestEnd(test: TestCase, result: TestResult): void {
    if (result.status === 'passed') {
      this.passed++;
      return;
    }
    if (result.status === 'skipped') {
      return;
    }
    const meta = attachment(result, 'vrt-result');
    const failure: Failure = { title: test.title, ...(meta ? JSON.parse(meta.toString()) : {}) };
    if (!meta) {
      failure.error = (result.error?.message ?? result.status).split('\n')[0];
    }
    if (this.failures.length < MAX_FAILURES) {
      failure.crops = {
        ref: attachment(result, 'vrt-crop-ref')?.toString('base64'),
        test: attachment(result, 'vrt-crop-test')?.toString('base64'),
        diff: attachment(result, 'vrt-crop-diff')?.toString('base64'),
      };
      failure.thumbnail = attachment(result, 'vrt-thumbnail')?.toString('base64');
    }
    this.failures.push(failure);
  }

  onEnd(result: FullResult): void {
    const plan: Plan = JSON.parse(readFileSync(process.env.VRT_PLAN!, 'utf8'));
    mkdirSync(OUT, { recursive: true });
    const sizeChanges = this.failures.filter((f) => f.sizeChanged).length;
    const syncHint = plan.test.local && this.failures.length > 0 && sizeChanges / this.failures.length > 0.5
      ? 'Most failures are height changes. The local database is probably out of date: sync the site (ddev drush drupal:sync --site=<SITE>) and run again.'
      : '';

    const results = {
      status: result.status,
      ref: plan.ref.env,
      test: plan.test.env,
      passed: this.passed,
      failed: this.failures.length,
      skipped: plan.skipped,
      syncHint,
      failures: this.failures.map(({ crops, thumbnail, ...rest }) => rest),
    };
    writeFileSync(join(OUT, 'results.json'), JSON.stringify(results, null, 2));

    const sites = [...new Set(this.failures.map((f) => f.site ?? f.title.split(' ')[0]))];
    const rows = this.failures.map((f, index) => {
      const site = f.site ?? f.title.split(' ')[0];
      const open = `<section class="failure" id="f${index + 1}" data-site="${escape(site)}">`;
      if (f.error) {
        return `${open}<h2>${escape(f.title)}</h2><p class="error">Error: ${escape(f.error)}</p></section>`;
      }
      const heading = `${escape(site)} ${escape(f.scenario ?? f.title)} @${escape(f.viewport ?? '')}`;
      const facts = [
        `${f.diffPixels} pixels differ (${f.percent}%)`,
        f.sizeChanged ? `size changed: ${f.refSize?.join('x')} vs ${f.testSize?.join('x')}` : '',
        f.refStatus !== f.testStatus ? `HTTP status: ${f.refStatus} vs ${f.testStatus}` : '',
      ].filter(Boolean).join(' · ');
      const panel = (kind: string, label: string, data: string | undefined, alt: string) => (data
        ? `<figure class="panel ${kind}"><figcaption>${label}</figcaption><img src="data:image/jpeg;base64,${data}" alt="${alt}"></figure>`
        : '');
      const images = index < MAX_FAILURES && f.crops?.ref
        ? `<div class="images"><div class="crops">`
          + panel('ref', `Reference: ${escape(plan.ref.env)}`, f.crops.ref, 'Reference, around the change')
          + panel('test', `Test: ${escape(plan.test.env)}`, f.crops.test, 'Test side, around the change')
          + panel('diff', 'Difference (red: changed pixels)', f.crops.diff, 'Changed pixels in red')
          + `</div>${panel('page', `Whole page: ${escape(plan.test.env)}`, f.thumbnail, 'Whole page with the change outlined')}</div>`
        : `<p>Images for the first ${MAX_FAILURES} failures only; see the full Playwright report.</p>`;
      return `${open}<h2>${heading}</h2><p>${facts}</p>`
        + `<p>Open the page: <a href="${escape(f.refUrl ?? '')}">reference (${escape(plan.ref.env)})</a> · <a href="${escape(f.testUrl ?? '')}">test (${escape(plan.test.env)})</a></p>${images}</section>`;
    }).join('\n');
    const skipped = plan.skipped.length
      ? `<details class="skipped"><summary>${plan.skipped.length} skipped</summary><ul>${plan.skipped.map((s) => `<li>${escape(s.site)}: ${escape(s.reason)}</li>`).join('')}</ul></details>`
      : '';
    const toolbar = this.failures.length
      ? `<nav class="bar" aria-label="Failures">
<span class="group"><button type="button" data-go="-1" title="Previous failure (←)">‹</button><span id="pos"></span><button type="button" data-go="1" title="Next failure (→)">›</button></span>
<span class="group"><button type="button" data-site-go="-1" title="Previous site ([)">‹</button><span id="sitepos"></span><button type="button" data-site-go="1" title="Next site (])">›</button></span>
<span class="group toggles">Show:
<label><input type="checkbox" data-kind="ref" checked> Reference</label>
<label><input type="checkbox" data-kind="test" checked> Test</label>
<label><input type="checkbox" data-kind="diff" checked> Difference</label>
<label><input type="checkbox" data-kind="page" checked> Whole page</label></span>
<span class="group"><label><input type="checkbox" id="all"> All failures at once</label></span>
</nav>`
      : '';

    writeFileSync(join(OUT, 'vrt-summary.html'), `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>VRT: ${escape(plan.ref.env)} vs ${escape(plan.test.env)}</title>
<style>
body { font: 15px/1.4 system-ui, sans-serif; margin: 0 2rem 2rem; color: #222; }
h1 { margin-top: 1.5rem; }
.bar { position: sticky; top: 0; z-index: 1; background: #fff; border-bottom: 2px solid #222; padding: 0.5rem 0; display: flex; flex-wrap: wrap; gap: 0.5rem 2rem; align-items: center; }
.bar .group { display: inline-flex; gap: 0.5rem; align-items: center; }
.bar button { font: inherit; padding: 0.1rem 0.6rem; border: 1px solid #222; background: #fff; cursor: pointer; }
.bar button:disabled { opacity: 0.3; cursor: default; }
.bar label { white-space: nowrap; }
.failure { border-top: 1px solid #ccc; padding-top: 1rem; margin-top: 1rem; scroll-margin-top: 4rem; }
.js.one .failure { display: none; border-top: 0; }
.js.one .failure.current { display: block; }
.images { display: flex; gap: 2rem; align-items: flex-start; }
.crops { flex: 1; display: flex; gap: 1.5rem; min-width: 0; }
.crops .panel { flex: 1; min-width: 0; }
.panel { margin: 0; }
.panel figcaption { font-weight: 600; padding: 0.25rem 0; border-bottom: 3px solid #222; margin-bottom: 0.5rem; }
.panel.diff figcaption { border-bottom-color: #c00; }
.panel img { display: block; max-width: 100%; border: 1px solid #999; }
.panel.page { flex: 0 0 auto; max-width: 260px; }
.hide-ref .panel.ref, .hide-test .panel.test, .hide-diff .panel.diff, .hide-page .panel.page { display: none; }
.error { color: #b00; }
.skipped { margin-top: 2rem; }
</style></head><body>
<h1>VRT: ${escape(plan.ref.env)} (reference) vs ${escape(plan.test.env)} (test)</h1>
<p>${this.passed} passed, ${this.failures.length} failed, ${plan.skipped.length} skipped${sites.length ? ` · failures on ${sites.length} site(s)` : ''}.</p>
${syncHint ? `<p><strong>${escape(syncHint)}</strong></p>` : ''}
<p>What to do with a failure: see <a href="${DOC_URL}#fix-a-failing-scenario">Fix a Failing Scenario</a>.</p>
${toolbar}
${rows}
${skipped}
<script>
(() => {
  const root = document.documentElement;
  const failures = [...document.querySelectorAll('.failure')];
  if (!failures.length) return;
  const sites = [...new Set(failures.map((f) => f.dataset.site))];
  // Toggles are remembered between visits; private windows may refuse storage.
  const store = (key, value) => { try { localStorage.setItem('vrt-' + key, value); } catch (e) {} };
  const stored = (key) => { try { return localStorage.getItem('vrt-' + key); } catch (e) { return null; } };
  root.classList.add('js');
  let current = Math.max(0, failures.findIndex((f) => '#' + f.id === location.hash));
  const show = (index, scroll) => {
    current = Math.min(failures.length - 1, Math.max(0, index));
    failures.forEach((f, i) => f.classList.toggle('current', i === current));
    const site = failures[current].dataset.site;
    const inSite = failures.filter((f) => f.dataset.site === site);
    document.getElementById('pos').textContent = 'Failure ' + (current + 1) + ' of ' + failures.length;
    document.getElementById('sitepos').textContent = 'Site ' + (sites.indexOf(site) + 1) + ' of ' + sites.length + ': ' + site + ' (' + (inSite.indexOf(failures[current]) + 1) + ' of ' + inSite.length + ')';
    document.querySelector('[data-go="-1"]').disabled = current === 0;
    document.querySelector('[data-go="1"]').disabled = current === failures.length - 1;
    document.querySelector('[data-site-go="-1"]').disabled = sites.indexOf(site) === 0;
    document.querySelector('[data-site-go="1"]').disabled = sites.indexOf(site) === sites.length - 1;
    history.replaceState(null, '', '#' + failures[current].id);
    if (scroll) {
      root.classList.contains('one') ? window.scrollTo(0, 0) : failures[current].scrollIntoView();
    }
  };
  const goSite = (step) => {
    const target = sites[sites.indexOf(failures[current].dataset.site) + step];
    if (target) show(failures.findIndex((f) => f.dataset.site === target), true);
  };
  document.querySelectorAll('[data-go]').forEach((b) => b.addEventListener('click', () => show(current + Number(b.dataset.go), true)));
  document.querySelectorAll('[data-site-go]').forEach((b) => b.addEventListener('click', () => goSite(Number(b.dataset.siteGo))));
  document.querySelectorAll('.toggles input').forEach((input) => {
    const kind = input.dataset.kind;
    input.checked = stored('hide-' + kind) !== '1';
    root.classList.toggle('hide-' + kind, !input.checked);
    input.addEventListener('change', () => {
      root.classList.toggle('hide-' + kind, !input.checked);
      store('hide-' + kind, input.checked ? '0' : '1');
    });
  });
  const all = document.getElementById('all');
  all.checked = stored('all') === '1';
  root.classList.toggle('one', !all.checked);
  all.addEventListener('change', () => {
    root.classList.toggle('one', !all.checked);
    store('all', all.checked ? '1' : '0');
    show(current, true);
  });
  document.addEventListener('keydown', (event) => {
    if (event.target.closest('input, textarea, select') || event.metaKey || event.ctrlKey || event.altKey) return;
    if (event.key === 'ArrowRight') show(current + 1, true);
    else if (event.key === 'ArrowLeft') show(current - 1, true);
    else if (event.key === ']') goSite(1);
    else if (event.key === '[') goSite(-1);
    else return;
    event.preventDefault();
  });
  show(current, false);
})();
</script>
</body></html>
`);
  }
}
