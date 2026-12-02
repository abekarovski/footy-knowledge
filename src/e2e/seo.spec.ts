import { expect, expectHomeWithoutGame, gamesLink, register, singlePlayLink, test } from './support';

// Status codes and crawler files of issue #65, through nginx and the real app: an unknown path answers 404 with the
// SPA shell (the SPA still renders and sends the player on), robots.txt and sitemap.xml come from Laravel and vary by
// environment, and the preview card is a 1200 x 630 PNG. The stacks run APP_ENV=local, so this is the non-production
// answer: robots.txt disallows everything, there is no sitemap and every Laravel answer carries X-Robots-Tag: noindex.
// The production answers are in the Pest tests of tests/Feature/Seo.

/** Width and height from a PNG's IHDR chunk: the 8-byte signature, the chunk length, "IHDR", then two big-endian u32. */
function pngSize(png: Buffer): { width: number; height: number } {
    expect(png.subarray(0, 8).equals(Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a])), 'PNG signature').toBe(true);
    expect(png.subarray(12, 16).toString('latin1'), 'first chunk').toBe('IHDR');
    return { width: png.readUInt32BE(16), height: png.readUInt32BE(20) };
}

test.describe('unknown paths', () => {
    test('a player opening /no-such-page gets a 404 document and lands on Home', async ({ page }) => {
        await register(page);

        const response = await page.goto('/no-such-page');
        expect(response?.status()).toBe(404);
        await expectHomeWithoutGame(page);
    });

    test('a player opening /games/no-such-key gets a 404 document and lands on the Games page', async ({ page }) => {
        await register(page);

        const response = await page.goto('/games/no-such-key');
        expect(response?.status()).toBe(404);
        await expect(page).toHaveURL(/\/games$/);
        await expect(singlePlayLink(page, 'quickfire')).toBeVisible();
    });

    test('a guest opening /privacy gets 200', async ({ page }) => {
        const response = await page.goto('/privacy');
        expect(response?.status()).toBe(200);
        await expect(page.getByRole('heading', { name: 'Privacy policy', level: 1 })).toBeVisible();
    });
});

// The server renders each page's title; the SPA keeps it while the player stays on the path the server rendered and
// shows the plain site name once a navigation (a redirect included) lands anywhere else.
test.describe('tab title', () => {
    test('a guest on /privacy who follows the brand link to /login sees the site name', async ({ page }) => {
        await page.goto('/privacy');
        await expect(page).toHaveTitle('Privacy policy – Footy Knowledge');

        await page.getByRole('link', { name: 'Footy Knowledge', exact: true }).click();
        await expect(page).toHaveURL(/\/login$/);
        await expect(page).toHaveTitle('Footy Knowledge');
    });

    test('a guest on /privacy sees the server title again after Terms and Back', async ({ page }) => {
        await page.goto('/privacy');
        await expect(page).toHaveTitle('Privacy policy – Footy Knowledge');

        await page.getByRole('navigation', { name: 'Legal' }).getByRole('link', { name: 'Terms of service' }).click();
        await expect(page).toHaveURL(/\/terms$/);
        await expect(page).toHaveTitle('Footy Knowledge');

        await page.goBack();
        await expect(page).toHaveURL(/\/privacy$/);
        await expect(page).toHaveTitle('Privacy policy – Footy Knowledge');
    });

    test('a guest opening /games/quickfire is sent to /login and sees the site name', async ({ page }) => {
        await page.goto('/games/quickfire');
        await expect(page).toHaveURL(/\/login\?next=/);
        await expect(page.getByRole('button', { name: 'Log in', exact: true })).toBeVisible();
        await expect(page).toHaveTitle('Footy Knowledge');
    });

    test('a player keeps the page title on the page the server rendered and sees the site name after moving on', async ({ page }) => {
        await register(page);
        await expect(page).toHaveTitle('Footy Knowledge');

        await page.goto('/');
        await expectHomeWithoutGame(page);
        await expect(page).toHaveTitle('Footy Knowledge – Football quiz');

        await gamesLink(page).click();
        await expect(page).toHaveURL(/\/games$/);
        await expect(page).toHaveTitle('Footy Knowledge');

        await page.goto('/games/quickfire');
        await expect(page.getByRole('heading', { name: 'Quickfire', level: 1 })).toBeVisible();
        await expect(page).toHaveTitle('Quickfire – Footy Knowledge');
    });
});

test.describe('crawler files outside production', () => {
    test('robots.txt disallows everything, with no Sitemap line, and carries X-Robots-Tag: noindex', async ({ request }) => {
        const response = await request.get('/robots.txt');
        expect(response.status()).toBe(200);
        expect(response.headers()['content-type']).toMatch(/^text\/plain/);
        expect(response.headers()['x-robots-tag']).toBe('noindex');
        expect(await response.text()).toBe('User-agent: *\nDisallow: /\n');
    });

    test('sitemap.xml answers 404', async ({ request }) => {
        const response = await request.get('/sitemap.xml');
        expect(response.status()).toBe(404);
    });
});

test('the preview card is a 1200 x 630 PNG', async ({ request }) => {
    const response = await request.get('/images/og-card.png');
    expect(response.status()).toBe(200);
    expect(response.headers()['content-type']).toMatch(/^image\/png/);
    expect(pngSize(await response.body())).toEqual({ width: 1200, height: 630 });
});
