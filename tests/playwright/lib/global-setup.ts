import { chromium, type FullConfig } from '@playwright/test';
import fs from 'node:fs';
import { drush } from './drupal';

/**
 * Logs in as user 1 with a one-time login link and saves the session.
 */
export default async function globalSetup(config: FullConfig): Promise<void> {
  const { baseURL, launchOptions } = config.projects[0].use;
  const loginUrl = drush('user:login', `--uri=${baseURL}`, '--no-browser');
  fs.mkdirSync('.auth', { recursive: true });
  const browser = await chromium.launch(launchOptions);
  const page = await browser.newPage();
  await page.goto(loginUrl);
  await page.context().storageState({ path: '.auth/admin.json' });
  await browser.close();
}
