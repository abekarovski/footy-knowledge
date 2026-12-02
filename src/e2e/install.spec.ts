import type { Page } from '@playwright/test';
import { emulateStandalone, expect, IPHONE_UA, signedInNoGameStubs, signedInStubs, stubApi, stubInstallPrompt, test } from './support';

// The Install app button of issue #63 (components/InstallApp.vue, pwa/installPrompt.ts) on Home and on /account,
// stubbed API. Chromium's `beforeinstallprompt` is a synthetic event (stubInstallPrompt), iOS is the user agent
// (IPHONE_UA), standalone mode is emulated (emulateStandalone). Service workers are blocked (playwright.config.ts).

const PAGES = [
    { name: 'Home', path: '/', stubs: signedInNoGameStubs, ready: (page: Page) => page.getByRole('link', { name: 'Kick off' }) },
    { name: 'Account', path: '/account', stubs: signedInStubs, ready: (page: Page) => page.getByRole('heading', { name: 'Account', level: 1 }) },
];

/** Opens the page with a stubbed API and waits until it shows. */
async function open(page: Page, where: (typeof PAGES)[number]): Promise<void> {
    await stubApi(page, where.stubs());
    await page.goto(where.path);
    await expect(where.ready(page)).toBeVisible();
    await expect(page.getByTestId('loading')).toHaveCount(0);
}

function installButton(page: Page) {
    return page.getByRole('button', { name: 'Install app' });
}

for (const where of PAGES) {
    test.describe(where.name, () => {
        test('the captured beforeinstallprompt shows Install app, a real button, and a click prompts once', async ({ page }) => {
            const install = await stubInstallPrompt(page, 'accepted');
            await open(page, where);
            await expect(installButton(page)).toHaveCount(0);

            expect(await install.fire(), 'the app holds the event back (preventDefault)').toBe(true);
            await expect(installButton(page)).toBeVisible();
            expect(await installButton(page).evaluate((el) => el.tagName)).toBe('BUTTON');

            await installButton(page).click();
            await expect(installButton(page)).toHaveCount(0);
            expect(await install.prompts()).toBe(1);
        });

        test('a dismissed install dialog hides the button too, until the browser fires a new event', async ({ page }) => {
            const install = await stubInstallPrompt(page, 'dismissed');
            await open(page, where);
            await install.fire();
            await installButton(page).click();
            await expect(installButton(page)).toHaveCount(0);
            expect(await install.prompts()).toBe(1);

            await install.fire();
            await expect(installButton(page)).toBeVisible();
        });

        test('appinstalled hides the button', async ({ page }) => {
            const install = await stubInstallPrompt(page);
            await open(page, where);
            await install.fire();
            await expect(installButton(page)).toBeVisible();
            await page.evaluate(() => window.dispatchEvent(new Event('appinstalled')));
            await expect(installButton(page)).toHaveCount(0);
            expect(await install.prompts()).toBe(0);
        });

        test('no event, a non-iOS browser, not standalone: no button', async ({ page }) => {
            await open(page, where);
            await expect(installButton(page)).toHaveCount(0);
        });

        test.describe('on an iPhone', () => {
            test.use({ userAgent: IPHONE_UA });

            test('Install app opens a sheet with the Share steps that closes with Close', async ({ page }) => {
                await emulateStandalone(page, 'navigator', false);
                await open(page, where);
                expect(await page.evaluate(() => (navigator as Navigator & { standalone?: boolean }).standalone)).toBe(false);
                await expect(installButton(page)).toBeVisible();
                expect(await installButton(page).evaluate((el) => el.tagName)).toBe('BUTTON');

                await installButton(page).click();
                const dialog = page.getByRole('dialog', { name: 'Install app' });
                await expect(dialog).toBeVisible();
                await expect(dialog).toContainText('Tap Share, then Add to Home Screen.');
                await dialog.getByRole('button', { name: 'Close' }).click();
                await expect(page.getByRole('dialog')).toHaveCount(0);
                await expect(installButton(page)).toBeVisible();
            });

            test('display-mode standalone hides the button, also after beforeinstallprompt', async ({ page }) => {
                const install = await stubInstallPrompt(page);
                await emulateStandalone(page, 'display-mode');
                await open(page, where);
                expect(await page.evaluate(() => matchMedia('(display-mode: standalone)').matches)).toBe(true);
                await expect(installButton(page)).toHaveCount(0);
                await install.fire();
                // Give the app a render to show it, if it would.
                await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
                await expect(installButton(page)).toHaveCount(0);
            });

            test('navigator.standalone hides the button', async ({ page }) => {
                await emulateStandalone(page, 'navigator');
                await open(page, where);
                expect(await page.evaluate(() => (navigator as Navigator & { standalone?: boolean }).standalone)).toBe(true);
                await expect(installButton(page)).toHaveCount(0);
            });
        });
    });
}
