/**
 * One test per site x scenario x viewport from the plan. Each test captures
 * the reference and the test side in the same browser, then compares them.
 */
import { readFileSync } from 'node:fs';
import { expect, test, type Browser } from '@playwright/test';
import type { Plan, PlanSide } from '../bin/vrt.ts';
import { capture, IncompleteCapture, initScript } from '../lib/capture.ts';
import { compare, encodePng, summaryImages } from '../lib/compare.ts';
import { scenarioName, VIEWPORTS, type Scenario, type ViewportName } from '../lib/schema.ts';

if (!process.env.VRT_PLAN) {
  throw new Error('No plan. Start runs with npm run vrt, which plans the run first.');
}
const plan: Plan = JSON.parse(readFileSync(process.env.VRT_PLAN, 'utf8'));

async function shoot(browser: Browser, side: PlanSide, url: string, scenario: Scenario, viewport: ViewportName, storageState?: string) {
  const context = await browser.newContext({
    viewport: VIEWPORTS[viewport],
    deviceScaleFactor: 1,
    reducedMotion: 'reduce',
    colorScheme: 'light',
    locale: 'en-US',
    timezoneId: 'America/Los_Angeles',
    ignoreHTTPSErrors: side.local,
    storageState,
    httpCredentials: side.httpAuth
      ? { username: process.env.VRT_HTTP_USER ?? '', password: process.env.VRT_HTTP_PASSWORD ?? '', origin: new URL(url).origin }
      : undefined,
  });
  await context.addInitScript(initScript);
  try {
    // Retake a capture whose page didn't load properly (e.g. rate-limited),
    // backing off so the server can recover. This retries loading, never the
    // comparison.
    for (let attempt = 1; ; attempt++) {
      const page = await context.newPage();
      try {
        return await capture(page, url, scenario);
      }
      catch (error) {
        if (!(error instanceof IncompleteCapture) || attempt === 3) {
          throw error;
        }
        await new Promise((done) => setTimeout(done, attempt * 20000));
      }
      finally {
        await page.close();
      }
    }
  }
  finally {
    await context.close();
  }
}

for (const item of plan.items) {
  const title = `${item.site} ${scenarioName(item.scenario)} @${item.viewport}`;
  test(title, async ({ browser }, testInfo) => {
    testInfo.annotations.push(
      { type: 'ref', description: item.refUrl },
      { type: 'test', description: item.testUrl },
      { type: 'scenario', description: item.scenario.source },
    );
    const viewport = item.viewport as ViewportName;
    const [ref, tested] = await Promise.all([
      shoot(browser, plan.ref, item.refUrl, item.scenario, viewport, item.refState),
      shoot(browser, plan.test, item.testUrl, item.scenario, viewport, item.testState),
    ]);
    const result = compare(ref.png, tested.png, [...ref.imageBoxes, ...tested.imageBoxes]);

    const statusDiffers = ref.status !== tested.status;
    if (result.diffPixels > 0 || statusDiffers) {
      await testInfo.attach('ref', { body: ref.png, contentType: 'image/png' });
      await testInfo.attach('test', { body: tested.png, contentType: 'image/png' });
      await testInfo.attach('diff', { body: encodePng(result.diff), contentType: 'image/png' });
      const images = summaryImages(result);
      for (const side of ['ref', 'test', 'diff'] as const) {
        await testInfo.attach(`vrt-crop-${side}`, { body: images[side], contentType: 'image/jpeg' });
      }
      await testInfo.attach('vrt-thumbnail', { body: images.thumbnail, contentType: 'image/jpeg' });
      const [width, height] = result.refSize;
      await testInfo.attach('vrt-result', {
        contentType: 'application/json',
        body: JSON.stringify({
          site: item.site,
          scenario: scenarioName(item.scenario),
          viewport: item.viewport,
          refUrl: item.refUrl,
          testUrl: item.testUrl,
          diffPixels: result.diffPixels,
          percent: Math.round((result.diffPixels / (width * height)) * 10000) / 100,
          refSize: result.refSize,
          testSize: result.testSize,
          sizeChanged: result.sizeChanged,
          refStatus: ref.status,
          testStatus: tested.status,
        }),
      });
    }

    expect(statusDiffers, `HTTP status differs: ${plan.ref.env} ${ref.status}, ${plan.test.env} ${tested.status}`).toBe(false);
    const sizeNote = result.sizeChanged
      ? ` Size changed: ${result.refSize.join('x')} (${plan.ref.env}) vs ${result.testSize.join('x')} (${plan.test.env}).`
      : '';
    expect(result.diffPixels, `${result.diffPixels} pixels differ.${sizeNote}`).toBe(0);
  });
}
