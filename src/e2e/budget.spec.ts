import { test } from './support';

// Build budgets for issue #13, chromium project only (the config keeps this file out of mobile). The build checks
// read public/build/manifest.json from the mounted src after the Vite build; the browser checks watch the requests.
// Every test is fixme until its stage un-fixmes it, sees it fail, then builds what makes it pass.

test.describe('stage 1', () => {
    test.fixme('no assets/motion- file is in the entry closure', async () => {});
});

test.describe('stage 5', () => {
    test.describe('build', () => {
        test.fixme('the entry and its static imports are at most 70 kB gzip (level 9)', async () => {});
        test.fixme('all CSS is at most 12 kB gzip (level 9)', async () => {});
        test.fixme('font assets are woff2 only', async () => {});
        test.fixme('exactly the 8 expected font files ship', async () => {});
        test.fixme('confetti- is reachable only through dynamic imports', async () => {});
    });

    test.describe('browser', () => {
        test.fixme('/login requests no motion-*.js', async () => {});
        test.fixme('/ requests no motion-*.js', async () => {});
        test.fixme('/play without a personal best requests no confetti-*.js', async () => {});
        test.fixme('on Longest Word the Connections board chunk is requested before its tab is tapped', async () => {});
    });
});
