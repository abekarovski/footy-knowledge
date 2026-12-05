import type { Locator, Page } from '@playwright/test';
import { expect, test } from './support';

// The kit/ board parts on /dev/kit (issue #13, stage 1e): GameStage, ActionDock, AnswerSheet, Tile and TimerRing in
// every state (pages/devkit/KitBoardDemos.vue). The chromium and mobile projects run with reduced motion; the
// "motion on" block switches it off for the flip, shake and pulse checks. /dev/kit is open without a login on a
// local stack (APP_ENV=local).

const TILE_STATES = ['closed', 'open', 'right', 'wrong', 'missed', 'selected', 'disabled', 'pending'] as const;

/** Every state element of pages/devkit/KitBoardDemos.vue. */
const STATES = [
    ...TILE_STATES.map((s) => `kit-tile-${s}`),
    'kit-tile-static',
    'kit-tile-flip',
    'kit-tile-flip-target',
    'kit-tile-shake',
    'kit-tile-shake-target',
    'kit-tile-check',
    'kit-timer-normal',
    'kit-timer-urgent',
    'kit-stage-demo',
];

/** Keyframe keys an animation may carry: the bookkeeping ones plus transform and opacity. */
const ALLOWED_KEYS = ['offset', 'computedOffset', 'easing', 'composite', 'transform', 'opacity'];

async function openKit(page: Page): Promise<Locator> {
    await page.goto('/dev/kit');
    const section = page.getByTestId('devkit-kit-board');
    await expect(section).toBeVisible();
    return section;
}

/**
 * The element's size and its place in the content of the demo's stage scroller: neither a scroll of the scroller nor
 * of the dev kit page counts as a move.
 */
function placed(demo: Locator, testId: string): Promise<{ x: number; y: number; width: number; height: number }> {
    return demo.evaluate((root, id) => {
        const scroller = root.querySelector('[data-testid="stage-scroll"]')!;
        const outer = scroller.getBoundingClientRect();
        const r = scroller.querySelector(`[data-testid="${id}"]`)!.getBoundingClientRect();
        return { x: Math.round(r.x - outer.x), y: Math.round(r.y - outer.y + scroller.scrollTop), width: Math.round(r.width), height: Math.round(r.height) };
    }, testId);
}

async function box(locator: Locator) {
    const b = await locator.boundingBox();
    expect(b, `${locator} has a box`).not.toBeNull();
    return { ...b!, bottom: b!.y + b!.height };
}

/** The number of running animations on the element and its descendants. */
function animationCount(locator: Locator): Promise<number> {
    return locator.evaluate((el) => el.getAnimations({ subtree: true }).length);
}

test('the section has a heading and every state is visible', async ({ page }) => {
    const section = await openKit(page);
    await expect(section.getByRole('heading', { level: 2 })).toBeVisible();
    for (const id of STATES) {
        await expect(page.getByTestId(id), id).toBeVisible();
    }
});

test('tiles are real buttons of at least 48 px, a static tile is not, and each shows its state', async ({ page }) => {
    await openKit(page);
    for (const state of TILE_STATES) {
        const tile = page.getByTestId(`kit-tile-${state}`);
        expect(await tile.evaluate((el) => el.tagName), state).toBe('BUTTON');
        await expect(tile, state).toHaveAttribute('type', 'button');
        await expect(tile, state).toHaveAttribute('data-state', state === 'pending' ? 'closed' : state);
        const box = (await tile.boundingBox())!;
        expect(box.width, state).toBeGreaterThanOrEqual(48);
        expect(box.height, state).toBeGreaterThanOrEqual(48);
    }
    const still = page.getByTestId('kit-tile-static');
    expect(await still.evaluate((el) => el.tagName)).toBe('DIV');
    await expect(still.getByRole('button')).toHaveCount(0);

    await expect(page.getByTestId('kit-tile-disabled')).toBeDisabled();
    await expect(page.getByTestId('kit-tile-selected')).toHaveAttribute('aria-pressed', 'true');
    await expect(page.getByTestId('kit-tile-closed')).not.toHaveAttribute('aria-busy', 'true');
    await expect(page.getByTestId('kit-tile-pending')).toHaveAttribute('aria-busy', 'true');
});

test('right, wrong and missed tiles carry an icon and a word, not colour alone', async ({ page }) => {
    await openKit(page);
    for (const [state, word] of [
        ['right', 'Right'],
        ['wrong', 'Wrong'],
        ['missed', 'Missed'],
    ] as const) {
        const tile = page.getByTestId(`kit-tile-${state}`);
        await expect(tile, state).toContainText(word);
        await expect(tile, state).toHaveAccessibleName(new RegExp(`\\b${word}\\b`));
        if (state !== 'missed') await expect(tile.locator('svg'), state).toHaveCount(1);
    }
    await expect(page.getByTestId('kit-tile-open')).not.toContainText(/Right|Wrong|Missed/);
});

test('a tapped tile shows the checking state within 100 ms, then resolves', async ({ page }) => {
    await openKit(page);
    const tile = page.getByTestId('kit-tile-check');
    await tile.scrollIntoViewIfNeeded();
    await expect(tile).toHaveAttribute('data-state', 'closed');
    await expect(tile).not.toHaveAttribute('aria-busy', 'true');

    // Click in the page and wait frame by frame for aria-busy: the time from the click to the first frame with it.
    const elapsed = await tile.evaluate(
        (el) =>
            new Promise<number>((resolve) => {
                const start = performance.now();
                (el as HTMLElement).click();
                const check = () => {
                    if (el.getAttribute('aria-busy') === 'true') resolve(performance.now() - start);
                    else if (performance.now() - start > 1000) resolve(Infinity);
                    else requestAnimationFrame(check);
                };
                check();
                requestAnimationFrame(check);
            }),
    );
    expect(elapsed).toBeLessThanOrEqual(100);
    await expect(tile).toHaveAttribute('data-state', 'right');
    await expect(tile).not.toHaveAttribute('aria-busy', 'true');
});

test('the timer shows whole seconds, is a timer, and turns urgent under 10 s', async ({ page }) => {
    await openKit(page);
    const normal = page.getByTestId('kit-timer-normal');
    const urgent = page.getByTestId('kit-timer-urgent');
    await expect(normal).toHaveAttribute('role', 'timer');
    await expect(urgent).toHaveAttribute('role', 'timer');
    await expect(normal).toHaveAccessibleName(/time left/i);
    await expect(normal).toHaveAttribute('data-urgent', 'false');
    await expect(urgent).toHaveAttribute('data-urgent', 'true');
    await expect(normal).toContainText('42');
    await expect(urgent).toContainText('7');
    await expect(normal).not.toContainText('.');
    // Reduced motion: the urgent ring does not pulse.
    expect(await animationCount(urgent)).toBe(0);
});

test('shake is off under reduced motion; the flip is a fade', async ({ page }) => {
    await openKit(page);
    const target = page.getByTestId('kit-tile-shake-target');
    await page.getByTestId('kit-tile-shake').click();
    expect(await animationCount(target)).toBe(0);

    const flipTarget = page.getByTestId('kit-tile-flip-target');
    const names = await page.evaluate(() => {
        (document.querySelector('[data-testid="kit-tile-flip"]') as HTMLElement).click();
        return new Promise<string[]>((resolve) =>
            requestAnimationFrame(() =>
                resolve(
                    document
                        .querySelector('[data-testid="kit-tile-flip-target"]')!
                        .getAnimations({ subtree: true })
                        .map((a) => (a as CSSAnimation).animationName),
                ),
            ),
        );
    });
    expect(names).toEqual(['fx-fade']);
    await expect(flipTarget).toHaveAttribute('data-state', 'open');
});

test('the stage scroller holds the board and then the dock; the dock holds the teleport targets, the tried row last', async ({ page }) => {
    // Below 1024 px: the tried row is shown in the dock.
    await page.setViewportSize({ width: 390, height: 844 });
    await openKit(page);
    const demo = page.getByTestId('kit-stage-demo');
    const scroller = demo.getByTestId('stage-scroll');
    await expect(scroller).toHaveCSS('container-type', 'size');
    await expect(scroller).toHaveCSS('container-name', /\bstage\b/);
    await expect(scroller).toHaveCSS('overflow-y', 'auto');

    // The stage (the board only), then the dock under it, both in the scroller.
    const stage = scroller.getByTestId('stage');
    const dock = scroller.getByTestId('dock');
    await expect(stage.getByTestId('board')).toBeVisible();
    await expect(dock).toBeVisible();
    await expect(stage.getByTestId('dock')).toHaveCount(0);
    expect(
        await scroller.evaluate((el) =>
            Boolean(
                el.querySelector('[data-testid="stage"]')!.compareDocumentPosition(el.querySelector('[data-testid="dock"]')!) &
                    Node.DOCUMENT_POSITION_FOLLOWING,
            ),
        ),
        'the stage comes before the dock',
    ).toBe(true);
    expect((await box(dock)).y, 'the dock starts under the stage').toBeGreaterThanOrEqual((await box(stage)).bottom);
    expect((await box(dock)).y, 'the dock starts under the board').toBeGreaterThanOrEqual((await box(stage.getByTestId('board'))).bottom);

    expect(await dock.evaluate((el) => [...el.children].map((c) => c.id))).toEqual(['dock-status', 'dock-action', 'dock-input', 'dock-tried']);

    // The tried chips are a row of the dock, in flow, below the action and the input.
    const tried = dock.locator('#dock-tried');
    await expect(tried.locator(':scope > *')).toHaveCount(2);
    await expect(tried).toHaveCSS('position', 'static');
    const row = await box(tried);
    expect(row.y, 'the tried row is below the action row').toBeGreaterThanOrEqual((await box(dock.locator('#dock-action'))).bottom);
    expect(row.y, 'the tried row is below the input').toBeGreaterThanOrEqual((await box(dock.locator('#dock-input form'))).bottom);
    expect(row.bottom, 'the tried row is inside the dock').toBeLessThanOrEqual((await box(dock)).bottom);

    // The board in the stage, the status, the action and the input in the dock (teleported from the board).
    await expect(dock.locator('#dock-status')).toContainText('Tap a tile');
    await expect(dock.locator('#dock-action').getByRole('button')).not.toHaveCount(0);
    await expect(stage.getByRole('textbox')).toHaveCount(0);
    for (const button of await dock.getByRole('button').all()) {
        const b = (await button.boundingBox())!;
        expect(b.height, (await button.textContent()) ?? '').toBeGreaterThanOrEqual(48);
    }
});

test('the answer sheet: labelled input, submit emits; focus and opening leave the board its size and place', async ({ page }) => {
    await openKit(page);
    const demo = page.getByTestId('kit-stage-demo');
    await demo.scrollIntoViewIfNeeded();
    await expect(demo.getByTestId('stage-scroll')).toHaveCount(1);
    const before = { board: await placed(demo, 'board'), stage: await placed(demo, 'stage') };
    const unmoved = async (when: string) => {
        expect(await placed(demo, 'board'), `board ${when}`).toEqual(before.board);
        expect(await placed(demo, 'stage'), `stage ${when}`).toEqual(before.stage);
    };

    const input = page.getByLabel('Your word', { exact: true });
    await expect(input).toBeVisible();
    await expect(input).toHaveAttribute('enterkeyhint', 'go');
    await expect(input).toHaveAttribute('autocomplete', 'off');
    await expect(input).toHaveAttribute('autocapitalize', 'characters');
    await input.focus();
    await unmoved('with the row input focused');

    await input.fill('MODRIC');
    await input.press('Enter');
    await expect(page.getByTestId('kit-answer-emitted')).toHaveText('submit: MODRIC');
    await input.fill('KROOS');
    await demo.getByRole('button', { name: 'Lock in' }).click();
    await expect(page.getByTestId('kit-answer-emitted')).toHaveText('submit: KROOS');

    // The sheet variant opens in the dock's flow, below the action row and over nothing of the board, focused and
    // scrolled into view; the board neither moves in the scroller nor changes its size.
    await demo.getByRole('button', { name: 'Guess column A' }).click();
    const column = page.getByLabel('Column A', { exact: true });
    await expect(column).toBeFocused();
    const sheet = demo.getByTestId('dock').locator('form.kit-answer--sheet');
    await expect(sheet).toHaveCount(1);
    await expect(sheet).toHaveCSS('position', 'static');
    await unmoved('with the sheet open');
    const open = await box(sheet);
    expect(open.y, 'the sheet is below the action row').toBeGreaterThanOrEqual((await box(demo.locator('#dock-action'))).bottom);
    expect(open.y, 'the sheet is not over the board').toBeGreaterThanOrEqual((await box(demo.getByTestId('board'))).bottom);
    const view = await box(demo.getByTestId('stage-scroll'));
    const field = await box(column);
    expect(field.y, 'the input is scrolled into the scroller').toBeGreaterThanOrEqual(view.y);
    expect(field.bottom, 'the input is scrolled into the scroller').toBeLessThanOrEqual(view.bottom);
    await column.fill('Real Madrid');
    await column.press('Enter');
    await expect(page.getByTestId('kit-answer-emitted')).toHaveText('submit: Real Madrid');
    await expect(column).toHaveCount(0);
    await unmoved('after the sheet submitted');

    await demo.getByRole('button', { name: 'Guess column A' }).click();
    await demo.getByRole('button', { name: 'Cancel' }).click();
    await expect(page.getByLabel('Column A', { exact: true })).toHaveCount(0);
    await expect(page.getByTestId('kit-answer-emitted')).toHaveText('cancel');
    await unmoved('after Cancel');
});

test('the keyboard adds room under the dock and scrolls the focused input above it; the board keeps its size', async ({ page }) => {
    // A stand-in visual viewport, so the test can open a "keyboard" of 300 px.
    await page.addInitScript(() => {
        const target = new EventTarget();
        const fake = Object.assign(target, { height: window.innerHeight, width: window.innerWidth, offsetTop: 0, offsetLeft: 0, scale: 1 });
        (window as unknown as { __vv: typeof fake }).__vv = fake;
        Object.defineProperty(window, 'visualViewport', { configurable: true, get: () => fake });
    });
    await openKit(page);
    const demo = page.getByTestId('kit-stage-demo');
    await expect(demo.getByTestId('stage-scroll')).toHaveCount(1);
    const dock = demo.getByTestId('dock');
    const input = demo.getByLabel('Your word', { exact: true });
    await input.focus();
    // The demo frame at the bottom of the window, as the match screen is, so the keyboard covers its input.
    await demo.evaluate((el) => el.scrollIntoView({ block: 'end' }));
    const paddingBottom = () => dock.evaluate((el) => parseFloat(getComputedStyle(el).paddingBottom));
    const keyboard = (height: number) =>
        page.evaluate((h) => {
            const vv = (window as unknown as { __vv: EventTarget & { height: number } }).__vv;
            vv.height = window.innerHeight - h;
            vv.dispatchEvent(new Event('resize'));
        }, height);
    const above = (await page.evaluate(() => window.innerHeight)) - 300;
    const before = { padding: await paddingBottom(), height: (await box(dock)).height, board: await placed(demo, 'board') };
    expect((await box(input)).bottom, 'the input starts where the keyboard will be').toBeGreaterThan(above);

    await keyboard(300);
    await expect.poll(paddingBottom).toBeCloseTo(before.padding + 300, 0);
    await expect.poll(async () => (await box(input)).bottom, 'the input is above the keyboard').toBeLessThanOrEqual(above);
    await expect(input).toBeFocused();
    await expect(dock).toHaveAttribute('data-lifted', 'true');
    await expect(dock).toHaveCSS('transform', 'none');
    expect(await placed(demo, 'board'), 'board with the keyboard open').toEqual(before.board);

    await keyboard(0);
    await expect.poll(paddingBottom).toBeCloseTo(before.padding, 0);
    await expect(dock).not.toHaveAttribute('data-lifted', 'true');
    await expect.poll(async () => (await box(dock)).height).toBeCloseTo(before.height, 0);
    expect(await placed(demo, 'board'), 'board with the keyboard closed').toEqual(before.board);
});

test('no horizontal overflow', async ({ page }) => {
    await openKit(page);
    const width = await page.evaluate(() => window.innerWidth);
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
});

test.describe('motion on', () => {
    test.use({ reducedMotion: 'no-preference' });

    test('a tap during a flip is not lost', async ({ page }) => {
        await openKit(page);
        const target = page.getByTestId('kit-tile-flip-target');
        await target.scrollIntoViewIfNeeded();
        await expect(page.getByTestId('kit-tile-flip-count')).toHaveText('0');
        const box = (await target.boundingBox())!;

        await page.getByTestId('kit-tile-flip').click();
        await expect(target).toHaveAttribute('data-state', 'open');
        expect(await animationCount(target), 'the flip runs').toBeGreaterThan(0);
        await page.mouse.click(box.x + box.width / 2, box.y + box.height / 2);
        await expect(page.getByTestId('kit-tile-flip-count')).toHaveText('1');
        await expect(target).not.toHaveCSS('pointer-events', 'none');
    });

    test('the urgent timer pulses; a wrong tile shakes', async ({ page }) => {
        await openKit(page);
        expect(await animationCount(page.getByTestId('kit-timer-urgent'))).toBeGreaterThan(0);
        expect(await animationCount(page.getByTestId('kit-timer-normal'))).toBe(0);
        const target = page.getByTestId('kit-tile-shake-target');
        await page.getByTestId('kit-tile-shake').click();
        expect(await animationCount(target)).toBeGreaterThan(0);
    });

    test('flip, shake and pulse move transform and opacity only', async ({ page }) => {
        // Samples the animations inside the section every frame from the first paint on.
        await page.addInitScript(() => {
            const seen: Record<string, string[]> = {};
            (window as unknown as { __animKeys: Record<string, string[]> }).__animKeys = seen;
            const sample = () => {
                const section = document.querySelector('[data-testid="devkit-kit-board"]');
                for (const a of document.getAnimations()) {
                    const effect = a.effect as KeyframeEffect | null;
                    const target = effect?.target as Element | null;
                    if (!effect || !target || !section?.contains(target)) continue;
                    const name =
                        (a as CSSAnimation).animationName ?? (a as CSSTransition).transitionProperty ?? 'script';
                    const keys = new Set<string>();
                    for (const frame of effect.getKeyframes()) for (const k of Object.keys(frame)) keys.add(k);
                    seen[`${name} on ${target.tagName.toLowerCase()}.${target.getAttribute('class') ?? ''}`] = [...keys];
                }
                requestAnimationFrame(sample);
            };
            requestAnimationFrame(sample);
        });
        await openKit(page);
        await page.getByTestId('kit-tile-flip').click();
        await page.getByTestId('kit-tile-shake').click();
        await page.getByTestId('kit-tile-check').click();
        const tile = (await page.getByTestId('kit-tile-closed').boundingBox())!;
        await page.mouse.move(tile.x + tile.width / 2, tile.y + tile.height / 2);
        await page.mouse.down();
        await page.waitForTimeout(150);
        await page.mouse.up();
        await page.getByTestId('kit-stage-demo').getByRole('button', { name: 'Guess column A' }).click();
        await page.waitForTimeout(800);

        const seen = await page.evaluate(() => (window as unknown as { __animKeys: Record<string, string[]> }).__animKeys);
        const names = Object.keys(seen).join('\n');
        expect(names, 'flip').toMatch(/flip/);
        expect(names, 'shake').toMatch(/fx-shake/);
        expect(names, 'pulse').toMatch(/pulse/);
        const offending = Object.entries(seen)
            .filter(([, keys]) => keys.some((k) => !ALLOWED_KEYS.includes(k)))
            .map(([what, keys]) => `${what}: ${keys.join(', ')}`);
        expect(offending).toEqual([]);
    });
});
