import { defineConfig } from '@playwright/test';

/**
 * Runs the plan bin/vrt.ts writes. Start runs with npm run vrt, not
 * npx playwright test, so the plan exists.
 */
export default defineConfig({
  testDir: './specs',
  outputDir: './output/test-results',
  timeout: 180000,
  // No retries: a scenario that only passes on retry is noise to fix in
  // capture.ts or the scenario, not to hide.
  retries: 0,
  fullyParallel: true,
  workers: Number(process.env.VRT_WORKERS) || 4,
  reporter: [
    ['list'],
    ['html', { outputFolder: './output/report', open: process.env.CI ? 'never' : 'on-failure' }],
    ['./reporters/summary.ts'],
  ],
  use: {
    browserName: 'chromium',
    launchOptions: {
      args: (process.env.VRT_CHROME_ARGS ?? '').split(' ').filter(Boolean),
    },
  },
});
