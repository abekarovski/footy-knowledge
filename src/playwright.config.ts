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
        // The app registers a service worker (issue #63). page.route does not see the requests a worker answers, so
        // stubbed pages would stop being stubbed after a navigation: workers are blocked unless a spec allows them
        // (offline.spec.ts with test.use, maintenance.spec.ts with browser.newContext). Contexts that fixtures make with
        // browser.newContext get this option too.
        serviceWorkers: 'block',
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },
    // chromium and mobile run with reduced motion, so no animation decides a result. Layout, Connections fit, visual and
    // budget checks run in chromium only (they set their own viewports); motion.spec.ts runs with motion on, alone.
    // maintenance.spec.ts runs in chromium only: it puts the shared app into maintenance for its own tests.
    projects: [
        {
            name: 'chromium',
            use: { ...devices['Desktop Chrome'], reducedMotion: 'reduce' },
            testIgnore: ['motion.spec.ts', 'tools/**'],
        },
        {
            name: 'mobile',
            use: { ...devices['Pixel 7'], reducedMotion: 'reduce' },
            testIgnore: ['motion.spec.ts', 'layout.spec.ts', 'connections-fit.spec.ts', 'budget.spec.ts', 'maintenance.spec.ts', 'tools/**'],
            grepInvert: /@visual/,
        },
        {
            name: 'motion',
            use: { ...devices['Pixel 7'], reducedMotion: 'no-preference' },
            testMatch: 'motion.spec.ts',
        },
        // Build tools, not tests: renders the app icons (e2e/tools/icons.ts) and the share card (e2e/tools/og-card.ts).
        // Only with E2E_TOOLS=1, so a normal run never sees it.
        ...(process.env.E2E_TOOLS === '1'
            ? [{ name: 'tools', use: { ...devices['Desktop Chrome'] }, testMatch: 'tools/*.ts' }]
            : []),
    ],
});
