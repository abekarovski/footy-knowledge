import { expect, test } from '@playwright/test';
import { mkdirSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

// Renders the link preview card (og:image and twitter:image of the public pages, issue #65) to
// public/images/og-card.png: 1200 x 630 at device scale 1. Not part of any test run: the `tools` project in
// playwright.config.ts exists only with E2E_TOOLS=1. From the repo root (the e2e service runs `playwright test`,
// so the file argument renders only this card, without it the icons run too):
//   docker compose run --rm -T -e E2E_TOOLS=1 e2e --project=tools e2e/tools/og-card.ts
// Run it again after editing icon.svg, the card below or the colours in resources/css/tokens.css, and commit the PNG.

const PUBLIC_DIR = fileURLToPath(new URL('../../public/', import.meta.url));
const OUT = `${PUBLIC_DIR}images/og-card.png`;
const WIDTH = 1200;
const HEIGHT = 630;

// The tokens of resources/css/tokens.css the card uses.
const NIGHT = '#0a0e1a'; // --c-night
const LINE = '#252e48'; // --c-line
const CHALK = '#f2f5ee'; // --c-chalk
const FLOODLIGHT = '#ffd21f'; // --c-floodlight

function dataUrl(path: string, type: string): string {
    return `data:${type};base64,${readFileSync(path).toString('base64')}`;
}

const icon = dataUrl(`${PUBLIC_DIR}icons/icon.svg`, 'image/svg+xml');
const display = dataUrl(`${PUBLIC_DIR}fonts/barlow-condensed-latin-800-italic.woff2`, 'font/woff2');

/** The ball on the left, the name in two lines with the tagline under a floodlight rule on the right. */
const html = `<!doctype html><html><head><style>
    @font-face { font-family: 'Barlow Condensed'; font-style: italic; font-weight: 800; src: url(${display}) format('woff2'); }
    html, body { margin: 0; padding: 0; background: ${NIGHT}; }
    body {
        width: ${WIDTH}px; height: ${HEIGHT}px; overflow: hidden; position: relative; box-sizing: border-box;
        display: flex; align-items: center; gap: 56px; padding: 0 96px 10px;
        font-family: 'Barlow Condensed', sans-serif; font-style: italic; font-weight: 800; text-transform: uppercase;
    }
    body::after { content: ''; position: absolute; left: 0; right: 0; bottom: 0; height: 10px; background: ${FLOODLIGHT}; }
    img { width: 380px; height: 380px; margin-left: -24px; flex: none; display: block; }
    .text { display: flex; flex-direction: column; min-width: 0; }
    h1 { margin: 0; color: ${CHALK}; font-size: 132px; line-height: 0.9; letter-spacing: 0.005em; }
    .rule { width: 132px; height: 10px; margin: 36px 0 28px; background: ${FLOODLIGHT}; transform: skewX(-12deg); }
    p { margin: 0; color: ${CHALK}; font-size: 56px; line-height: 1; letter-spacing: 0.06em; }
    .edge { position: absolute; left: 0; right: 0; bottom: 10px; height: 1px; background: ${LINE}; }
</style></head><body>
    <img alt="" src="${icon}">
    <div class="text"><h1>Footy<br>Knowledge</h1><div class="rule"></div><p>Football quiz</p></div>
    <div class="edge"></div>
</body></html>`;

mkdirSync(`${PUBLIC_DIR}images`, { recursive: true });

test('renders og-card.png', async ({ browser }) => {
    const context = await browser.newContext({ viewport: { width: WIDTH, height: HEIGHT }, deviceScaleFactor: 1 });
    const page = await context.newPage();
    await page.setContent(html);
    await expect(page.locator('img')).toHaveJSProperty('complete', true);
    // The title must be drawn in Barlow Condensed, not a fallback, and keep a margin to the right edge (the italic
    // overhang included: measured on a range of the text, not the box).
    expect(await page.evaluate(() => document.fonts.ready.then(() => document.fonts.check("italic 800 132px 'Barlow Condensed'")))).toBe(true);
    const right = await page.evaluate(() => {
        const range = document.createRange();
        range.selectNodeContents(document.querySelector('.text')!);
        return Math.max(...Array.from(range.getClientRects(), (r) => r.right));
    });
    expect(right, 'text inside the card').toBeLessThanOrEqual(WIDTH - 80);
    await page.screenshot({ path: OUT, omitBackground: false, clip: { x: 0, y: 0, width: WIDTH, height: HEIGHT } });
    await context.close();
});
