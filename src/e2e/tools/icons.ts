import { expect, test } from '@playwright/test';
import { mkdirSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

// Renders public/icons/icon.svg to the PNGs the web manifest and the page shell list. Not part of any test run:
// the `tools` project in playwright.config.ts exists only with E2E_TOOLS=1.
//   docker compose run --rm -T -e E2E_TOOLS=1 e2e --project=tools (in an issue stack: the issue skill's `stack <project> <issue> compose -- run ...`)
// Run it again after editing icon.svg and commit the PNGs.

const ICONS_DIR = fileURLToPath(new URL('../../public/icons/', import.meta.url));
const NIGHT = '#0a0e1a';

const svg = readFileSync(`${ICONS_DIR}icon.svg`, 'utf8');
const svgUrl = `data:image/svg+xml;base64,${Buffer.from(svg).toString('base64')}`;

/** A page with the icon drawn `scale` of the square, centred on a full-bleed Night square. */
function html(size: number, scale: number): string {
    const inner = Math.round(size * scale);
    return `<!doctype html><html><head><style>
        html, body { margin: 0; padding: 0; background: ${NIGHT}; }
        body { width: ${size}px; height: ${size}px; display: grid; place-items: center; overflow: hidden; }
        img { width: ${inner}px; height: ${inner}px; display: block; }
    </style></head><body><img alt="" src="${svgUrl}"></body></html>`;
}

// "any" icons use the whole square. The maskable icon keeps the artwork in the safe zone (a circle of 80 % of the
// square); the ball is a circle of 74 % of the artwork, so at 80 % scale it is 59 % of the icon.
const ICONS = [
    { file: 'icon-192.png', size: 192, scale: 1 },
    { file: 'icon-512.png', size: 512, scale: 1 },
    { file: 'icon-maskable-512.png', size: 512, scale: 0.8 },
];

mkdirSync(ICONS_DIR, { recursive: true });

for (const { file, size, scale } of ICONS) {
    test(`renders ${file}`, async ({ browser }) => {
        const context = await browser.newContext({ viewport: { width: size, height: size }, deviceScaleFactor: 1 });
        const page = await context.newPage();
        await page.setContent(html(size, scale));
        await expect(page.locator('img')).toHaveJSProperty('complete', true);
        await page.screenshot({ path: `${ICONS_DIR}${file}`, omitBackground: false, clip: { x: 0, y: 0, width: size, height: size } });
        await context.close();
    });
}
