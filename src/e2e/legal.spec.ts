import type { Page } from '@playwright/test';
import { expect, register, test } from './support';

// The public Privacy policy and Terms of service pages of issue #47 (pages/Privacy.vue, pages/Terms.vue, components/
// LegalPage.vue, components/LegalLinks.vue): open to guests and players, linked from Log in, Register and Account,
// and the privacy text Google's OAuth review reads. Real API; the phone-width checks are in layout.spec.ts.

const PAGES = [
    { path: '/privacy', link: 'Privacy policy', updated: '2 December 2026' },
    { path: '/terms', link: 'Terms of service', updated: '30 November 2026' },
];

/** The "Legal" navigation of the page (Log in, Register, Account, and the foot of the two legal pages). */
function legalNav(page: Page) {
    return page.getByRole('navigation', { name: 'Legal' });
}

for (const { path, link, updated } of PAGES) {
    test(`a guest opening ${path} stays on it, not on the login page`, async ({ page }) => {
        await page.goto(path);
        await expect(page).toHaveURL(new RegExp(`${path}$`));
        await expect(page.getByRole('heading', { name: link, level: 1 })).toBeVisible();
        await expect(page.getByText(`Last updated ${updated}`)).toBeVisible();
    });

    test(`GET ${path} answers 200 with the SPA`, async ({ page }) => {
        const response = await page.request.get(path);
        expect(response.status()).toBe(200);
        expect(await response.text()).toContain('<div id="app">');
    });

    test(`the Log in and Register pages link to ${path}`, async ({ page }) => {
        for (const from of ['/login', '/register']) {
            await page.goto(from);
            await legalNav(page).getByRole('link', { name: link }).click();
            await expect(page).toHaveURL(new RegExp(`${path}$`));
            await expect(page.getByRole('heading', { name: link, level: 1 })).toBeVisible();
        }
    });

    test(`a signed-in player opens ${path} directly and from the Account page`, async ({ page }) => {
        await register(page);
        await page.goto('/account');
        const legal = page.getByRole('region', { name: 'Privacy and terms', exact: true });
        await legal.getByRole('link', { name: link }).click();
        await expect(page).toHaveURL(new RegExp(`${path}$`));
        await expect(page.getByRole('heading', { name: link, level: 1 })).toBeVisible();

        await page.goto('/');
        await page.goto(path);
        await expect(page).toHaveURL(new RegExp(`${path}$`));
        await expect(page.getByRole('heading', { name: link, level: 1 })).toBeVisible();
    });
}

test('the two legal pages link to each other and back to the app', async ({ page }) => {
    await page.goto('/privacy');
    await legalNav(page).getByRole('link', { name: 'Terms of service' }).click();
    await expect(page.getByRole('heading', { name: 'Terms of service', level: 1 })).toBeVisible();
    await legalNav(page).getByRole('link', { name: 'Privacy policy' }).click();
    await expect(page.getByRole('heading', { name: 'Privacy policy', level: 1 })).toBeVisible();
    await page.getByRole('link', { name: 'Footy Knowledge' }).click();
    await expect(page).toHaveURL(/\/login$/);
});

test('the privacy policy lists what is stored, the Google scopes, no selling and how to delete the account', async ({ page }) => {
    await page.goto('/privacy');
    const main = page.getByRole('main');
    for (const item of [
        'Email address',
        'Name',
        'Google account id',
        'Game results',
        'Leaderboard entries',
        'Duels',
        'Content problem reports',
        'Word suggestions',
        'Sign-in session data',
    ]) {
        await expect(main).toContainText(item);
    }
    await expect(main).toContainText('only the openid, email and profile scopes');
    await expect(main).toContainText('Your data is not sold');
    await expect(main).toContainText('not shared with third parties for advertising');
    await expect(main).toContainText('The site shows no ads. Cloudflare, which delivers the site, adds its Web Analytics script, which counts page views without cookies.');
    await expect(main).not.toContainText('loads no external scripts');
    await expect(main).toContainText('a copy of the offline screen with two font files, so a page opened without network shows it');
    await expect(main).toContainText('a few settings whose contents never leave your device');
    await expect(main).toContainText('each page load also sends a short technical report to our server log');
    await expect(main).toContainText('the page\'s address (the path only, nothing after it)');
    await expect(main).toContainText('which of the site\'s files and requests loaded and how long they took');
    await expect(main).toContainText('On iPhone and iPad page loads, and on any page that has not started after a few seconds, the page also fetches the app\'s files again to check them and reports how each was delivered (the cache status, age and request id the host reports, its size and a short fingerprint made from the first characters of a hash of its contents)');
    await expect(main).toContainText('the addresses of the files in the site\'s offline copies and the state of its service worker');
    await expect(main).toContainText('the addresses and rule counts of its stylesheets');
    await expect(main).toContainText('whether the browser is online and the tab visible');
    await expect(main).toContainText('a random code that ties the parts of one report together');
    await expect(main).toContainText('the names (never the contents) of the site\'s cookies, stored settings and offline copies');
    await expect(main).toContainText('Your browser keeps the most recent report, and each page load replaces it; a report that could not be sent stays with it and goes out with the next page load.');
    await expect(main).not.toContainText('until the next page load sends it');

    const deletion = page.getByRole('region', { name: 'Deleting your account' });
    await expect(deletion).toContainText('/account');
    await expect(deletion).toContainText('Delete account');
    await expect(deletion).toContainText('Deleted player');

    const contact = page.getByRole('link', { name: 'aleks.bekjarovski@gmail.com' });
    await expect(contact).toHaveAttribute('href', 'mailto:aleks.bekjarovski@gmail.com');
    expect((await contact.boundingBox())?.height).toBeGreaterThanOrEqual(48);
});

test('the terms have sections for acceptable use, no warranty, account termination and changes', async ({ page }) => {
    await page.goto('/terms');
    for (const name of ['Acceptable use', 'No warranty', 'Account termination', 'Changes to these terms']) {
        await expect(page.getByRole('heading', { name, level: 2 })).toBeVisible();
    }
});
