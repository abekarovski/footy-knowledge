import { defineConfig, devices } from '@playwright/test';

// Browser tests against the running app (docker compose stack behind Traefik). Run them with ../e2e.sh.
export default defineConfig({
    testDir: './e2e',
    outputDir: './storage/e2e/results',
    // One shared app database and a login throttle: tests run one at a time.
    workers: 1,
    fullyParallel: false,
    forbidOnly: !!process.env.CI,
    retries: 0,
    timeout: 120_000,
    expect: { timeout: 10_000 },
    reporter: [['list'], ['html', { outputFolder: './storage/e2e/report', open: 'never' }]],
    use: {
        baseURL: process.env.E2E_BASE_URL ?? 'https://local-footy-knowledge.com',
        // The local certificate is self-signed.
        ignoreHTTPSErrors: true,
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },
    projects: [
        { name: 'chromium', use: { ...devices['Desktop Chrome'] } },
        { name: 'mobile', use: { ...devices['Pixel 7'] } },
    ],
});
