import { defineConfig, devices } from '@playwright/test';

const baseURL = process.env.BASE_URL ?? 'http://suhumsci.test';
const host = new URL(baseURL).hostname;

export default defineConfig({
  testDir: './specs',
  // Canvas editor tests share one Drupal site, so run them one at a time.
  workers: 1,
  fullyParallel: false,
  timeout: 120_000,
  expect: { timeout: 20_000 },
  retries: process.env.CI ? 1 : 0,
  reporter: [['list'], ['html', { open: 'never' }]],
  globalSetup: './lib/global-setup.ts',
  use: {
    baseURL,
    storageState: '.auth/admin.json',
    screenshot: 'only-on-failure',
    trace: 'retain-on-failure',
    viewport: { width: 1600, height: 1000 },
    launchOptions: {
      // Local *.test hosts resolve for curl but not for Chromium's resolver.
      args: process.env.HOST_RESOLVER === 'off' ? [] : [`--host-resolver-rules=MAP ${host} 127.0.0.1`],
    },
  },
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'], viewport: { width: 1600, height: 1000 } } }],
});
