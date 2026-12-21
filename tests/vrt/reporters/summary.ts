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

    const rows = this.failures.map((f, index) => {
      const heading = `${escape(f.site ?? '')} ${escape(f.scenario ?? f.title)} @${escape(f.viewport ?? '')}`;
      if (f.error) {
        return `<section><h2>${escape(f.title)}</h2><p class="error">Error: ${escape(f.error)}</p></section>`;
      }
      const facts = [
        `${f.diffPixels} pixels differ (${f.percent}%)`,
        f.sizeChanged ? `size changed: ${f.refSize?.join('x')} vs ${f.testSize?.join('x')}` : '',
        f.refStatus !== f.testStatus ? `HTTP status: ${f.refStatus} vs ${f.testStatus}` : '',
      ].filter(Boolean).join(' · ');
      const panel = (label: string, data: string | undefined, alt: string, extra = '') => (data
        ? `<figure class="panel ${extra}"><figcaption>${label}</figcaption><img src="data:image/jpeg;base64,${data}" alt="${alt}"></figure>`
        : '');
      const images = index < MAX_FAILURES && f.crops?.ref
        ? `<div class="images"><div class="crops">`
          + panel(`Reference: ${escape(plan.ref.env)}`, f.crops.ref, 'Reference, around the change')
          + panel(`Test: ${escape(plan.test.env)}`, f.crops.test, 'Test side, around the change')
          + panel('Difference (red: changed pixels)', f.crops.diff, 'Changed pixels in red', 'diff')
          + `</div>${panel(`Whole page: ${escape(plan.test.env)}`, f.thumbnail, 'Whole page with the change outlined', 'thumb')}</div>`
        : '';
      return `<section id="f${index}"><h2>${heading}</h2><p>${facts}</p>`
        + `<p>Open the page: <a href="${escape(f.refUrl ?? '')}">reference (${escape(plan.ref.env)})</a> · <a href="${escape(f.testUrl ?? '')}">test (${escape(plan.test.env)})</a></p>${images}</section>`;
    }).join('\n');
    const more = this.failures.length > MAX_FAILURES
      ? `<p>${this.failures.length - MAX_FAILURES} more in the full Playwright report.</p>`
      : '';
    const skipped = plan.skipped.length
      ? `<h2>Skipped</h2><ul>${plan.skipped.map((s) => `<li>${escape(s.site)}: ${escape(s.reason)}</li>`).join('')}</ul>`
      : '';

    writeFileSync(join(OUT, 'vrt-summary.html'), `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>VRT: ${escape(plan.ref.env)} vs ${escape(plan.test.env)}</title>
<style>
body { font: 15px/1.4 system-ui, sans-serif; margin: 2rem; color: #222; }
section { border-top: 1px solid #ccc; padding-top: 1rem; margin-top: 1rem; }
.images { display: flex; gap: 2rem; align-items: flex-start; }
.crops { flex: 1; display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 1.5rem; }
.panel { margin: 0; }
.panel figcaption { font-weight: 600; padding: 0.25rem 0; border-bottom: 3px solid #222; margin-bottom: 0.5rem; }
.panel.diff figcaption { border-bottom-color: #c00; }
.panel img { display: block; max-width: 100%; border: 1px solid #999; }
.panel.thumb { flex: 0 0 auto; max-width: 260px; }
.error { color: #b00; }
</style></head><body>
<h1>VRT: ${escape(plan.ref.env)} (reference) vs ${escape(plan.test.env)} (test)</h1>
<p>${this.passed} passed, ${this.failures.length} failed, ${plan.skipped.length} skipped.</p>
${syncHint ? `<p><strong>${escape(syncHint)}</strong></p>` : ''}
<p>What to do with a failure: see "Fix a Failing Scenario" in docs/VisualRegressionTesting.md.</p>
${rows}
${more}
${skipped}
</body></html>
`);
  }
}
