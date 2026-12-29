import { defineConfig } from '@playwright/test';

export default defineConfig({
  testDir: './tests',
  timeout: 60_000,
  expect: { timeout: 10_000 },
  fullyParallel: false,
  workers: 1,
  use: {
    baseURL: process.env.WP_TEST_URL ?? 'http://127.0.0.1:8087',
    browserName: 'chromium',
    locale: 'de-DE',
    headless: true,
  },
});
