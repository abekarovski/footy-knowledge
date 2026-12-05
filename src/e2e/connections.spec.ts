import type { Locator, Page } from '@playwright/test';
import { connectionsSet, expect, expectGameLoaded, fixture, kickOff, register, signedInStubs, status, stubApi, tab, test, type Content } from './support';

// The Connections board of issue #13 (stage 4): two columns of eight, a right pick draws a line in the pair's colour
// (a transform-scaled mask), a wrong pick shakes and is refused with the existing text, missed lines are dashed at
// the end, a tapped tile is aria-busy while the server checks it, and the status and the result live in the dock
// (the stage holds nothing but the board). The rules and texts are the original's (game.spec.ts covers the flow).
// The motion-on checks run in `test.describe` blocks with reducedMotion 'no-preference' (chromium and mobile).

/** The pair colours of the board (LINK), by the left item's id modulo ten. */
const LINK = ['#ffd21f', '#ff7a7f', '#6aaeff', '#c792ff', '#ff9f43', '#4dd8e8', '#ff6bd6', '#b8f15a', '#ffffff', '#f5b58c'];

function rgb(hex: string): string {
    const n = parseInt(hex.slice(1), 16);
    return `rgb(${(n >> 16) & 255}, ${(n >> 8) & 255}, ${n & 255})`;
}

type Set_ = Content['connections'][number];

async function openConnections(page: Page): Promise<Set_> {
    await register(page);
    await kickOff(page);
    await tab(page, 'Connections');
    return connectionsSet(page);
}

function item(page: Page, side: 'left' | 'right', text: string): Locator {
    return page.getByTestId(`connections-${side}`).getByRole('button').filter({ has: page.getByText(text, { exact: true }) });
}

/** Links one pair; returns the id of the left item (its `data-li`). */
async function link(page: Page, left: string, right: string): Promise<number> {
    const tile = item(page, 'left', left);
    const id = Number(await tile.getAttribute('data-li'));
    await tile.click();
    await item(page, 'right', right).click();
    return id;
}

/** What the page's animations did, recorded from before the first script runs (animationstart bubbles in capture). */
type Anim = { name: string; keys: string[] };

async function recordAnimations(page: Page): Promise<void> {
    await page.addInitScript(() => {
        const w = window as unknown as { __anims: Anim[] };
        w.__anims = [];
        document.addEventListener(
            'animationstart',
            (e) => {
                const target = e.target as Element;
                const anim = target.getAnimations().find((a) => (a as CSSAnimation).animationName === e.animationName);
                const keys = new Set<string>();
                for (const frame of (anim?.effect as KeyframeEffect | null | undefined)?.getKeyframes() ?? []) {
                    for (const key of Object.keys(frame)) keys.add(key);
                }
                w.__anims.push({ name: e.animationName, keys: [...keys] });
            },
            true,
        );
    });
}

function animations(page: Page): Promise<Anim[]> {
    return page.evaluate(() => (window as unknown as { __anims: Anim[] }).__anims);
}

const ALLOWED_KEYS = ['offset', 'computedOffset', 'easing', 'composite', 'transform', 'opacity'];

test.describe('the board', () => {
    test('shows two columns of eight and keeps the pressed semantics of the left items', async ({ page }) => {
        const set = await openConnections(page);
        const left = page.getByTestId('connections-left');
        const right = page.getByTestId('connections-right');
        await expect(left.getByRole('button')).toHaveCount(8);
        await expect(right.getByRole('button')).toHaveCount(8);
        await expect(page.getByTestId('board').getByTestId('connections-title')).toHaveText(set.title);

        const first = item(page, 'left', set.pairs[0][0]);
        await expect(first).toHaveAttribute('aria-pressed', 'false');
        await first.click();
        await expect(first).toHaveAttribute('aria-pressed', 'true');
        await first.click();
        await expect(first).toHaveAttribute('aria-pressed', 'false');
    });

    test('a right pick draws a line in the pair colour and links both items', async ({ page }) => {
        const set = await openConnections(page);
        const [left, right] = set.pairs[0];
        const id = await link(page, left, right);

        await expect(page.getByTestId('connections-left').getByTestId('connections-linked')).toHaveCount(1);
        const line = page.getByTestId('connections-line');
        await expect(line).toHaveCount(1);
        await expect(line).toHaveAttribute('data-kind', 'linked');
        await expect(line).toHaveAttribute('data-left', String(id));
        const style = await line.evaluate((el) => {
            const s = getComputedStyle(el);
            return { stroke: s.stroke, dash: s.strokeDasharray };
        });
        expect(style.stroke).toBe(rgb(LINK[id % LINK.length]));
        expect(style.dash).toBe('none');
        await expect(page.getByTestId('dock')).toContainText('Right!');
    });

    test('a wrong pick is refused with the existing text and marks the item missed', async ({ page }) => {
        const set = await openConnections(page);
        const [left] = set.pairs[0];
        const [, wrongRight] = set.pairs[1];
        await item(page, 'left', left).click();
        await item(page, 'right', wrongRight).click();

        await expect(page.getByTestId('dock')).toContainText(`Wrong: ${left} doesn’t go with ${wrongRight}.`);
        const missed = page.getByTestId('connections-left').getByTestId('connections-missed');
        await expect(missed).toHaveCount(1);
        await expect(missed).toHaveAttribute('data-state', 'wrong');
        await expect(missed).toContainText(left);
        await expect(page.getByTestId('connections-linked')).toHaveCount(0);
        await expect(page.getByTestId('connections-line')).toHaveCount(0);
        // The right item stays open for another pair.
        await expect(item(page, 'right', wrongRight)).toBeEnabled();
    });

    test('picking on the right first asks for an item on the left', async ({ page }) => {
        const set = await openConnections(page);
        await item(page, 'right', set.pairs[0][1]).click();
        await expect(page.getByTestId('dock')).toContainText('Pick an item on the left first.');
    });

    test('finishing draws the missed lines dashed and the result plate in the dock', async ({ page }) => {
        const set = await openConnections(page);
        const id = await link(page, set.pairs[0][0], set.pairs[0][1]);
        await expect(page.getByTestId('connections-linked')).toHaveCount(1);

        await page.getByTestId('dock').getByRole('button', { name: 'Finish' }).click();
        const dialog = page.getByRole('dialog');
        await expect(dialog).toContainText('Finish Connections? Anything not linked counts as missed.');
        await dialog.getByRole('button', { name: 'Finish' }).click();

        const dock = page.getByTestId('dock');
        await expect(dock.getByTestId('status-head')).toHaveText('+2 points');
        await expect(dock).toContainText('1 of 8 linked. Dashed lines show the ones you missed.');
        await expect(dock.getByRole('button', { name: 'Next: Quickfire' })).toBeVisible();

        const lines = page.getByTestId('connections-line');
        await expect(lines).toHaveCount(8);
        await expect(page.getByTestId('connections-line').and(page.locator('[data-kind="missed"]'))).toHaveCount(7);
        const dashes = await lines.evaluateAll((els) =>
            els.map((el) => ({ kind: el.getAttribute('data-kind'), left: el.getAttribute('data-left'), dash: getComputedStyle(el).strokeDasharray })),
        );
        for (const d of dashes) {
            if (d.kind === 'missed') expect(d.dash, `missed line of item ${d.left} is dashed`).not.toBe('none');
            else expect(d.dash, 'the linked line is solid').toBe('none');
        }
        await expect(page.getByTestId('connections-left').getByTestId('connections-missed')).toHaveCount(7);
        await expect(page.getByTestId('connections-left').getByRole('button')).toHaveCount(0);
        await expect(page.getByTestId('connections-right').getByRole('button')).toHaveCount(7);
        await expect(page.getByTestId('connections-right').getByRole('button').first()).toBeDisabled();
        expect(id).toBeGreaterThanOrEqual(0);
    });
});

test.describe('the dock and the stage', () => {
    test('the status, the action and the result are in the dock, the stage holds only the board', async ({ page }) => {
        const set = await openConnections(page);
        const stage = page.getByTestId('stage');
        const dock = page.getByTestId('dock');

        await expect(dock.getByTestId('status-head')).toHaveText('8 left to link');
        await expect(dock).toContainText('Tap any item on the left, then its match on the right.');
        await expect(dock.getByRole('button', { name: 'Finish' })).toBeVisible();
        await expect(stage.getByTestId('status-head')).toHaveCount(0);
        await expect(stage.getByRole('textbox')).toHaveCount(0);
        await expect(stage.getByRole('button', { name: 'Finish' })).toHaveCount(0);
        await expect(page.getByTestId('status-head')).toHaveCount(1);
        // The rule is not above the board.
        await expect(stage).not.toContainText('Link each item on the left to its match on the right.');

        await item(page, 'left', set.pairs[0][0]).click();
        await expect(dock).toContainText(`Now pick the match for ${set.pairs[0][0]}.`);
        await expect(stage.getByTestId('status-head')).toHaveCount(0);
    });

    test('a full round ends in the dock with the next round button', async ({ page }) => {
        test.setTimeout(120_000);
        const set = await openConnections(page);
        for (const [k, [left, right]] of set.pairs.entries()) {
            await link(page, left, right);
            await expect(page.getByTestId('connections-left').getByTestId('connections-linked')).toHaveCount(k + 1);
        }
        const dock = page.getByTestId('dock');
        await expect(dock.getByTestId('status-head')).toHaveText('+16 points');
        await expect(dock).toContainText('8 of 8 linked.');
        await expect(page.getByTestId('connections-line')).toHaveCount(8);
        await expect(page.getByTestId('stage').getByTestId('status-head')).toHaveCount(0);
        await dock.getByRole('button', { name: 'Next: Quickfire' }).click();
        await expect(page.getByRole('tab', { name: 'Quickfire', exact: true, selected: true })).toBeVisible();
        await expect(status(page)).toHaveCount(1);
    });
});

test.describe('a round of ten from before the change', () => {
    test('a finished one still shows its ten pairs and how many were linked', async ({ page }) => {
        const unexpected = await stubApi(page, signedInStubs({ 'GET /api/games/current': { json: fixture('finished-game-legacy-connections.json') } }));
        await page.goto('/play');
        await expectGameLoaded(page);
        await tab(page, 'Connections');
        for (const side of ['left', 'right'] as const) {
            await expect(page.getByTestId(`connections-${side}`).locator('.cn-text')).toHaveCount(10);
        }
        await expect(page.getByTestId('dock')).toContainText('8 of 10 linked. Dashed lines show the ones you missed.');
        await expect(page.getByTestId('dock').getByTestId('status-head')).toHaveText('+16 points');
        await expect(page.getByTestId('connections-line')).toHaveCount(10);
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });
});

test.describe('checking state', () => {
    test('the tapped tile is aria-busy within 100 ms while the match request is delayed', async ({ page }) => {
        const set = await openConnections(page);
        await page.route('**/connections/match', async (route) => {
            await new Promise((done) => setTimeout(done, 1500));
            await route.continue();
        });
        const [left, right] = set.pairs[0];
        await item(page, 'left', left).click();
        const target = item(page, 'right', right);
        await target.click();
        await expect(target).toHaveAttribute('aria-busy', 'true', { timeout: 100 });
        // No second pick goes out while the first is with the server.
        await item(page, 'right', set.pairs[1][1]).click();
        await expect(page.getByTestId('connections-left').getByTestId('connections-linked')).toHaveCount(1);
        await expect(page.getByTestId('connections-linked')).toHaveCount(1);
        await expect(page.getByTestId('connections-left').getByTestId('connections-missed')).toHaveCount(0);
        await expect(page.getByTestId('connections-line')).toHaveCount(1);
    });
});

test.describe('motion on', () => {
    test.use({ reducedMotion: 'no-preference' });

    test('a right pick draws the line with a transform-only animation', async ({ page }) => {
        await recordAnimations(page);
        const set = await openConnections(page);
        await link(page, set.pairs[0][0], set.pairs[0][1]);
        await expect(page.getByTestId('connections-line')).toHaveCount(1);
        await expect.poll(async () => (await animations(page)).some((a) => a.name.startsWith('connections-draw'))).toBe(true);
        for (const anim of (await animations(page)).filter((a) => a.name.startsWith('connections-draw'))) {
            expect(anim.keys, 'the line draw animates transform').toContain('transform');
            expect(anim.keys.filter((k) => !ALLOWED_KEYS.includes(k)), 'only transform and opacity keyframes').toEqual([]);
        }
    });

    test('a wrong pick shakes the tile', async ({ page }) => {
        await recordAnimations(page);
        const set = await openConnections(page);
        await link(page, set.pairs[0][0], set.pairs[1][1]);
        await expect(page.getByTestId('connections-left').getByTestId('connections-missed')).toHaveCount(1);
        await expect.poll(async () => (await animations(page)).some((a) => a.name === 'fx-shake')).toBe(true);
        await expect(page.getByTestId('dock')).toContainText(`Wrong: ${set.pairs[0][0]} doesn’t go with ${set.pairs[1][1]}.`);
    });

    test('the missed lines draw in when the round ends', async ({ page }) => {
        await recordAnimations(page);
        await openConnections(page);
        await page.getByTestId('dock').getByRole('button', { name: 'Finish' }).click();
        await page.getByRole('dialog').getByRole('button', { name: 'Finish' }).click();
        await expect(page.getByTestId('connections-line')).toHaveCount(8);
        await expect(page.getByTestId('connections-line').first()).toHaveAttribute('data-kind', 'missed');
        await expect.poll(async () => (await animations(page)).filter((a) => a.name.startsWith('connections-draw')).length).toBeGreaterThanOrEqual(8);
        for (const anim of await animations(page)) {
            expect(anim.keys.filter((k) => !ALLOWED_KEYS.includes(k)), `keyframes of ${anim.name}`).toEqual([]);
        }
    });

    test('the next left item clicked during the line draw still registers', async ({ page }) => {
        const set = await openConnections(page);
        await link(page, set.pairs[0][0], set.pairs[0][1]);
        const next = item(page, 'left', set.pairs[1][0]);
        await next.click();
        await expect(next).toHaveAttribute('aria-pressed', 'true');
        await item(page, 'right', set.pairs[1][1]).click();
        await expect(page.getByTestId('connections-left').getByTestId('connections-linked')).toHaveCount(2);
    });
});

test.describe('360x640', () => {
    test.use({ viewport: { width: 360, height: 640 }, hasTouch: true });

    test('nothing overflows sideways and every item is a full touch target', async ({ page }) => {
        const set = await openConnections(page);
        await link(page, set.pairs[0][0], set.pairs[0][1]);
        await expect(page.getByTestId('connections-line')).toHaveCount(1);

        const metrics = await page.evaluate(() => ({ scroll: document.documentElement.scrollWidth, inner: window.innerWidth, y: document.documentElement.scrollHeight, h: window.innerHeight }));
        expect(metrics.scroll, 'document scrollWidth').toBeLessThanOrEqual(metrics.inner);
        expect(metrics.y, 'document scrollHeight').toBeLessThanOrEqual(metrics.h);

        const board = (await page.getByTestId('board').boundingBox())!;
        for (const side of ['left', 'right'] as const) {
            const tiles = page.getByTestId(`connections-${side}`).locator('> *');
            await expect(tiles).toHaveCount(8);
            for (let i = 0; i < 8; i++) {
                const box = (await tiles.nth(i).boundingBox())!;
                expect(box.x, `${side} ${i} left edge`).toBeGreaterThanOrEqual(board.x - 1);
                expect(box.x + box.width, `${side} ${i} right edge`).toBeLessThanOrEqual(board.x + board.width + 1);
                expect(box.x + box.width, `${side} ${i} inside the viewport`).toBeLessThanOrEqual(metrics.inner);
                expect(box.height, `${side} ${i} height`).toBeGreaterThanOrEqual(48);
            }
        }
        // The columns are side by side and do not overlap.
        const l = (await page.getByTestId('connections-left').boundingBox())!;
        const r = (await page.getByTestId('connections-right').boundingBox())!;
        expect(l.x + l.width).toBeLessThanOrEqual(r.x);
    });

    // The dock follows the board in the stage's scroller (#73): eight rows and the dock are taller than this screen.
    test('the board scrolls with the dock after it, nothing covers an item, and Finish is reached by scrolling', async ({ page }) => {
        await openConnections(page);
        const scroller = page.getByTestId('stage-scroll');
        const dock = page.getByTestId('dock');
        const finish = dock.getByRole('button', { name: 'Finish', exact: true });
        await expect(finish).toBeVisible();
        await page.evaluate(() => document.fonts.ready.then(() => undefined));

        const size = await scroller.evaluate((el) => ({ scroll: el.scrollHeight, client: el.clientHeight, overflowY: getComputedStyle(el).overflowY }));
        expect(size.scroll, 'the board and the dock are taller than the scroller').toBeGreaterThan(size.client);
        expect(size.overflowY).toBe('auto');
        await expect(scroller.getByTestId('dock'), 'the dock is in the scroller').toHaveCount(1);
        const stage = (await page.getByTestId('stage').boundingBox())!;
        expect((await dock.boundingBox())!.y, 'the dock starts after the stage').toBeGreaterThanOrEqual(stage.y + stage.height - 0.5);

        // From the top of the scroller to its end in steps: an item that is wholly inside it is what a tap on it hits and
        // the dock does not lie over it; the title and every item are wholly inside at one step at least.
        const walk = await scroller.evaluate((el) => {
            const parts = [...el.querySelectorAll('[data-testid="connections-title"], [data-testid="connections-left"] > *, [data-testid="connections-right"] > *')];
            const seen = parts.map(() => false);
            const covered: string[] = [];
            const max = el.scrollHeight - el.clientHeight;
            for (let top = 0; ; top = Math.min(max, top + 20)) {
                el.scrollTop = top;
                const view = el.getBoundingClientRect();
                const under = el.querySelector('[data-testid="dock"]')!.getBoundingClientRect();
                parts.forEach((part, i) => {
                    const r = part.getBoundingClientRect();
                    if (r.top < view.top - 0.5 || r.bottom > view.bottom + 0.5) return;
                    seen[i] = true;
                    const hit = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
                    if (!hit || !part.contains(hit) || under.top < r.bottom - 0.5) covered.push(`${part.textContent?.trim()} at scrollTop ${top}`);
                });
                if (top >= max) break;
            }
            el.scrollTop = 0;
            return { parts: parts.length, never: parts.filter((_, i) => !seen[i]).map((part) => part.textContent?.trim()), covered };
        });
        expect(walk).toEqual({ parts: 17, never: [], covered: [] });

        // At the end of the scroller the whole dock is on screen and Finish is what a tap on it hits; the page stands.
        await scroller.evaluate((el) => (el.scrollTop = el.scrollHeight));
        const end = (await dock.boundingBox())!;
        const view = await page.evaluate(() => ({ inner: window.innerHeight, scroll: document.documentElement.scrollHeight, y: window.scrollY }));
        expect(end.y + end.height, 'dock bottom').toBeLessThanOrEqual(view.inner + 0.5);
        expect(view.scroll, 'document scrollHeight').toBeLessThanOrEqual(view.inner);
        expect(view.y, 'document scroll position').toBe(0);
        const hit = await finish.evaluate((el) => {
            const r = el.getBoundingClientRect();
            return r.top >= 0 && r.bottom <= window.innerHeight + 0.5 && el.contains(document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2));
        });
        expect(hit, 'Finish is on screen and uncovered').toBe(true);
        await finish.click();
        await page.getByRole('dialog').getByRole('button', { name: 'Finish' }).click();
        await expect(page.getByTestId('connections-line')).toHaveCount(8);
    });
});
