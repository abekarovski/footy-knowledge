import type { Page } from '@playwright/test';
import { expect, expectHomeWithoutGame, register, test } from './support';

// /dev/kit is local only: the server writes <meta name="dev-kit"> only when APP_ENV is local (the e2e stack is),
// and the router registers the page only when that meta is in the document.

function heading(page: Page) {
    return page.getByRole('heading', { name: 'Dev kit', level: 1 });
}

/** Serves /dev/kit without the dev-kit meta, as any environment other than local does. */
async function stripDevKitMeta(page: Page): Promise<void> {
    await page.route('**/dev/kit', async (route) => {
        const response = await route.fetch();
        // A fulfilled document fails Chromium's local network access check for the websocket to localhost, so the
        // reverb-key meta goes too: this test is about the dev-kit meta, not the realtime connection.
        const body = (await response.text())
            .replace(/<meta name="dev-kit"[^>]*>/, '')
            .replace(/<meta name="reverb-key"[^>]*>/, '');
        await route.fulfill({ response, body });
    });
}

test('a guest opens /dev/kit in the local environment', async ({ page }) => {
    await page.goto('/dev/kit');

    await expect(page).toHaveURL(/\/dev\/kit$/);
    await expect(heading(page)).toBeVisible();
    await expect(page.locator('meta[name="dev-kit"]')).toHaveAttribute('content', '1');

    // Every entry of the index leads to its section on the page (the section files come and go with the kit).
    const sections = page.locator('main > section');
    const links = page.getByRole('navigation', { name: 'Sections' }).getByRole('link');
    await expect(links).toHaveCount(await sections.count());
    for (const link of await links.all()) {
        const id = ((await link.getAttribute('href')) ?? '').replace(/^#/, '');
        await expect(page.locator(`main > section[id="${id}"]`)).toHaveCount(1);
    }
});

test('a logged-in player opens /dev/kit too', async ({ page }) => {
    await register(page);
    await page.goto('/dev/kit');

    await expect(page).toHaveURL(/\/dev\/kit$/);
    await expect(heading(page)).toBeVisible();
});

test('without the dev-kit meta /dev/kit does not exist: a guest lands on the login page', async ({ page }) => {
    await stripDevKitMeta(page);
    await page.goto('/dev/kit');

    // The catch-all sends it to /, and / sends a guest to the login page (no "next", the target was /).
    await expect(page).toHaveURL(/\/login$/);
    await expect(page.locator('meta[name="dev-kit"]')).toHaveCount(0);
    await expect(heading(page)).toHaveCount(0);
});

test('without the dev-kit meta /dev/kit does not exist: a player lands on /', async ({ page }) => {
    await register(page);
    await stripDevKitMeta(page);
    await page.goto('/dev/kit');

    await expect(page).toHaveURL(/\/$/);
    await expectHomeWithoutGame(page);
    await expect(heading(page)).toHaveCount(0);
});
