import { defineConfig } from '@playwright/test';

/** Unit tests for the suite's own code: npm run test:unit --prefix tests/vrt */
export default defineConfig({
  testDir: '.',
  testMatch: ['lib/**/*.test.ts', 'gate/**/*.test.ts'],
  outputDir: './output/unit-results',
  reporter: 'list',
});
