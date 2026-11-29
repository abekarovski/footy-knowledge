import { expect, test } from './support';

// The page shell of issue #13 stage 5: a web manifest with icons, theme-color and viewport-fit=cover.

interface ManifestIcon {
    src: string;
    sizes: string;
    type: string;
    purpose?: string;
}

interface Manifest {
    name: string;
    short_name: string;
    start_url: string;
    display: string;
    background_color: string;
    theme_color: string;
    icons: ManifestIcon[];
}

test.describe('web manifest', () => {
    test('is served as a manifest with the app identity and colours', async ({ request }) => {
        const response = await request.get('/manifest.webmanifest');
        expect(response.status()).toBe(200);
        expect(response.headers()['content-type']).toMatch(/^application\/(manifest\+json|json)/);

        const manifest = (await response.json()) as Manifest;
        expect(manifest.name).toBeTruthy();
        expect(manifest.short_name).toBeTruthy();
        expect(manifest.start_url).toBeTruthy();
        expect(manifest.display).toBe('standalone');
        expect(manifest.background_color).toBe('#0a0e1a');
        expect(manifest.theme_color).toBe('#0a0e1a');
    });

    test('lists 192, 512 and maskable 512 icons that all answer as PNG', async ({ request }) => {
        const manifest = (await (await request.get('/manifest.webmanifest')).json()) as Manifest;
        expect(Array.isArray(manifest.icons)).toBe(true);

        const any = manifest.icons.filter((i) => (i.purpose ?? 'any') === 'any');
        expect(any.map((i) => i.sizes)).toEqual(expect.arrayContaining(['192x192', '512x512']));
        expect(manifest.icons.some((i) => i.sizes === '512x512' && i.purpose === 'maskable')).toBe(true);

        for (const icon of manifest.icons) {
            const res = await request.get(icon.src);
            expect(res.status(), icon.src).toBe(200);
            expect(res.headers()['content-type'], icon.src).toMatch(/^image\/png/);
            expect(icon.type).toBe('image/png');
        }
    });
});

test.describe('page shell', () => {
    test('/login carries theme-color, viewport-fit=cover and the manifest link', async ({ page }) => {
        await page.goto('/login');

        await expect(page.locator('meta[name="theme-color"]')).toHaveAttribute('content', '#0a0e1a');
        await expect(page.locator('meta[name="viewport"]')).toHaveAttribute('content', /viewport-fit=cover/);
        await expect(page.locator('link[rel="manifest"]')).toHaveAttribute('href', '/manifest.webmanifest');
    });
});
