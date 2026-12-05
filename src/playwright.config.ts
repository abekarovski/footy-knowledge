import { defineConfig, devices } from '@playwright/test';

// The smoke set (e2e/smoke.spec.ts) and the bundle budget checks (e2e/budget.spec.ts) against the running app (docker
// compose stack behind Traefik). Run them with ../e2e.sh; the production gate runs them through full-suite.sh.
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
        // The app registers a service worker (issue #63). page.route does not see the requests a worker answers, so
        // stubbed pages would stop being stubbed after a navigation: workers are blocked. Contexts that fixtures make
        // with browser.newContext get this option too.
        serviceWorkers: 'block',
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },
    // chromium only, with reduced motion, so no animation decides a result (budget.spec.ts turns motion on for its
    // request checks).
    projects: [
        {
            name: 'chromium',
            use: { ...devices['Desktop Chrome'], reducedMotion: 'reduce' },
            testIgnore: ['tools/**'],
        },
        // Build tools, not tests: renders the app icons (e2e/tools/icons.ts) and the share card (e2e/tools/og-card.ts).
        // Only with E2E_TOOLS=1, so a normal run never sees it.
        ...(process.env.E2E_TOOLS === '1'
            ? [{ name: 'tools', use: { ...devices['Desktop Chrome'] }, testMatch: 'tools/*.ts' }]
            : []),
    ],
});
