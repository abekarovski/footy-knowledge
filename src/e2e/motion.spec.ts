import type { Page } from '@playwright/test';
import {
    boardLetters,
    DATA,
    expect,
    fixture,
    gameWithRoundsDone,
    kickOff,
    outOf,
    quickfireOption,
    quickfireQuestion,
    register,
    signedInStubs,
    status,
    stubApi,
    type Stubs,
    tab,
    test,
} from './support';

// Motion-on smoke for issue #13. Runs only in the motion project (Pixel 7, reducedMotion 'no-preference'); the
// chromium and mobile projects ignore this file. What a board spec or fx.spec.ts already proves with motion on is
// named in a comment where its test would be; this file keeps the checks across the boards and the confetti.

interface IntroLog {
    appeared: number;
    appearedAt: number[];
    removedAt: number[];
    tapAt: number;
}

type Spied = { __intro: IntroLog; __flies: string[]; __vt: number };

/**
 * Records, from before the first script runs, what a test cannot catch by polling: when `round-intro` is added and
 * removed and when the last pointerdown happened (performance.now, in the page), every text the `points-fly` layer
 * showed, and how often `document.startViewTransition` was called.
 */
async function spy(page: Page): Promise<void> {
    await page.addInitScript(() => {
        const w = window as unknown as Spied;
        w.__intro = { appeared: 0, appearedAt: [], removedAt: [], tapAt: 0 };
        w.__flies = [];
        w.__vt = 0;

        const start = document.startViewTransition?.bind(document);
        if (start) {
            document.startViewTransition = ((arg?: unknown) => {
                w.__vt++;
                return start(arg as never);
            }) as typeof document.startViewTransition;
        }

        window.addEventListener('pointerdown', () => (w.__intro.tapAt = performance.now()), true);

        const INTRO = '[data-testid="round-intro"]';
        const holdsIntro = (n: Node): boolean => n instanceof Element && (n.matches(INTRO) || n.querySelector(INTRO) !== null);
        new MutationObserver((records) => {
            for (const r of records) {
                for (const n of r.addedNodes) {
                    if (holdsIntro(n)) {
                        w.__intro.appeared++;
                        w.__intro.appearedAt.push(performance.now());
                    }
                }
                for (const n of r.removedNodes) if (holdsIntro(n)) w.__intro.removedAt.push(performance.now());
            }
            for (const layer of document.querySelectorAll('[data-testid="points-fly"]')) {
                const text = (layer.textContent ?? '').trim();
                if (text && w.__flies[w.__flies.length - 1] !== text) w.__flies.push(text);
            }
        }).observe(document, { childList: true, subtree: true, characterData: true });
    });
}

function read(page: Page, key: '__intro'): Promise<IntroLog>;
function read(page: Page, key: '__flies'): Promise<string[]>;
function read(page: Page, key: '__vt'): Promise<number>;
function read(page: Page, key: keyof Spied): Promise<unknown> {
    return page.evaluate((k) => (window as unknown as Spied)[k], key);
}

/** The game of the fixtures (id 42, Longest Word still to pick) opened on /play with a stubbed API. */
async function openMatch(page: Page): Promise<void> {
    await stubApi(page, signedInStubs());
    await page.goto('/play');
}

test.describe('stage 3', () => {
    test.describe('round intro', () => {
        test('round-intro shows when a round opens for the first time', async ({ page }) => {
            await spy(page);
            await openMatch(page);

            const intro = page.getByTestId('round-intro');
            await intro.waitFor({ state: 'visible', timeout: 10_000 });
            await expect(intro).toContainText('Longest Word');
            await expect(intro).toContainText('Stop the 12 letters');
            await expect(intro).toContainText('24');
            // It is not a dialog and holds no input.
            await expect(page.getByRole('dialog')).toHaveCount(0);
            await expect(intro.getByRole('button')).toHaveCount(0);

            // A round opened for the first time shows it too.
            await page.keyboard.press('Shift');
            await expect(intro).toHaveCount(0);
            await page.getByRole('tab', { name: 'Connections', exact: true }).click();
            await intro.waitFor({ state: 'visible', timeout: 10_000 });
            await expect(intro).toContainText('Connections');
            expect((await read(page, '__intro')).appeared).toBe(2);
        });

        test('round-intro disappears within 200 ms of a tap', async ({ page }) => {
            await spy(page);
            await openMatch(page);
            await page.getByTestId('round-intro').waitFor({ state: 'visible', timeout: 10_000 });

            // Tap the player's name: harmless, and the tap is a real pointerdown.
            const box = (await page.getByTestId('player-name').boundingBox())!;
            await page.touchscreen.tap(box.x + box.width / 2, box.y + box.height / 2);
            await expect(page.getByTestId('round-intro')).toHaveCount(0);

            const log = await read(page, '__intro');
            expect(log.appeared).toBe(1);
            expect(log.tapAt, 'the tap came while the intro showed').toBeGreaterThan(log.appearedAt[0]);
            expect(log.removedAt[0] - log.appearedAt[0], 'it left because of the tap, not its own 900 ms').toBeLessThan(850);
            expect(log.removedAt[0] - log.tapAt, 'ms from the tap to the intro leaving').toBeLessThanOrEqual(200);
        });

        test('round-intro does not show again for a round already opened', async ({ page }) => {
            await spy(page);
            await openMatch(page);
            await page.getByTestId('round-intro').waitFor({ state: 'visible', timeout: 10_000 });
            await page.keyboard.press('Shift');
            await expect(page.getByTestId('round-intro')).toHaveCount(0);

            await page.getByRole('tab', { name: 'Connections', exact: true }).click();
            await page.getByTestId('round-intro').waitFor({ state: 'visible', timeout: 10_000 });
            await page.keyboard.press('Shift');
            await expect(page.getByTestId('round-intro')).toHaveCount(0);

            // Back to Longest Word: the board shows, the intro does not come back.
            await page.getByRole('tab', { name: 'Longest Word', exact: true }).click();
            await expect(page.getByRole('tab', { name: 'Longest Word', exact: true, selected: true })).toBeVisible();
            await expect(page.getByRole('button', { name: 'Stop' })).toBeVisible();
            await page.waitForTimeout(400);
            await expect(page.getByTestId('round-intro')).toHaveCount(0);
            expect((await read(page, '__intro')).appeared, 'intros shown so far').toBe(2);

            // Nor after a reload of the same game.
            await page.reload();
            await expect(page.getByRole('button', { name: 'Stop' })).toBeVisible();
            await page.waitForTimeout(400);
            expect((await read(page, '__intro')).appeared, 'intros shown after the reload').toBe(0);
        });
    });

    test.describe('points', () => {
        /** A new account on Quickfire, with the intro skipped by the first tap on an answer. */
        async function onQuickfire(page: Page): Promise<void> {
            await spy(page);
            await register(page);
            await kickOff(page);
            await tab(page, 'Quickfire');
            await expect(page.getByTestId('question').getByTestId('question-number')).toHaveText('Question 1 of 10');
        }

        test('points-fly shows "+10" after a right Quickfire answer', async ({ page }) => {
            await onQuickfire(page);
            const q = await quickfireQuestion(page);
            await quickfireOption(page, q.options[q.answer]).click();

            await expect.poll(() => read(page, '__flies')).toContain('+10');
            await expect(page.getByTestId('score')).toHaveText(outOf(10, 194));
        });

        test('points-fly shows "-5" after a wrong Quickfire answer', async ({ page }) => {
            await onQuickfire(page);
            const q = await quickfireQuestion(page);
            await quickfireOption(page, q.options[(q.answer + 1) % 4]).click();

            // The sign is a hyphen-minus or the minus sign; either reads as "-5".
            await expect.poll(async () => (await read(page, '__flies')).some((t) => /^[-−]5$/.test(t))).toBe(true);
            await expect(page.getByTestId('score')).toHaveText(outOf(-5, 194));
        });

        test('score ends at the new total after the flights', async ({ page }) => {
            await onQuickfire(page);
            const q = await quickfireQuestion(page);
            await quickfireOption(page, q.options[q.answer]).click();

            await expect(page.getByText(`The answer is ${q.options[q.answer]}.`)).toBeVisible();
            await expect.poll(() => read(page, '__flies')).toContain('+10');
            // The chips remove themselves when their flight ends; the total stays.
            await expect(page.getByTestId('points-fly')).toHaveCount(0);
            await expect(page.getByTestId('score')).toHaveText(outOf(10, 194));
        });
    });

    test.describe('view transitions', () => {
        test('document.startViewTransition runs on a route change', async ({ page }) => {
            await spy(page);
            await stubApi(page, signedInStubs());
            await page.goto('/');
            await expect(page.getByRole('link', { name: 'Continue match' })).toBeVisible();
            expect(await page.evaluate(() => typeof document.startViewTransition), 'the browser supports view transitions').toBe('function');
            const before = await read(page, '__vt');

            await page.getByRole('link', { name: 'Continue match' }).click();
            await expect(page).toHaveURL(/\/play$/);
            await expect.poll(() => read(page, '__vt')).toBeGreaterThan(before);
        });

        test('document.startViewTransition runs on a round change', async ({ page }) => {
            await spy(page);
            await openMatch(page);
            await expect(page.getByRole('button', { name: 'Stop' })).toBeVisible();
            const before = await read(page, '__vt');

            await page.getByRole('tab', { name: 'Connections', exact: true }).click();
            await expect(page.getByRole('tab', { name: 'Connections', exact: true, selected: true })).toBeVisible();
            await expect.poll(() => read(page, '__vt')).toBeGreaterThan(before);
        });
    });
});

/** What every animation of the page animated, recorded from before the first script runs. */
interface KeyframeRecord {
    /** The board being played when it ran (set by the test). */
    board: string;
    kind: 'css' | 'waapi';
    name: string;
    keys: string[];
}

type KeyframeSpy = { __keyframes: KeyframeRecord[]; __board: string };

/**
 * Records the keyframe keys of every CSS animation (each `animationstart`, and a per-frame sweep of
 * `document.getAnimations()` for what starts and ends between two events) and every `Element.animate` call. CSS
 * transitions are not keyframes and are left out, and so are the browser's own view-transition animations
 * (`-ua-view-transition-*`: the user agent animates the snapshot group's size, not the app).
 */
async function recordKeyframes(page: Page): Promise<void> {
    await page.addInitScript(() => {
        const w = window as unknown as KeyframeSpy;
        w.__keyframes = [];
        w.__board = '';
        const seen = new WeakSet<Animation>();
        const keysOf = (a: Animation): string[] => [
            ...new Set(((a.effect as KeyframeEffect | null)?.getKeyframes() ?? []).flatMap((k) => Object.keys(k))),
        ];
        const note = (a: Animation): void => {
            if (seen.has(a)) return;
            if (typeof CSSTransition !== 'undefined' && a instanceof CSSTransition) return;
            const css = typeof CSSAnimation !== 'undefined' && a instanceof CSSAnimation;
            const name = css ? (a as CSSAnimation).animationName : a.id;
            if (name.startsWith('-ua-')) return;
            seen.add(a);
            w.__keyframes.push({ board: w.__board, kind: css ? 'css' : 'waapi', name, keys: keysOf(a) });
        };

        const animate = Element.prototype.animate;
        Element.prototype.animate = function (keyframes, options) {
            const a = animate.call(this, keyframes, options);
            note(a);
            return a;
        };
        document.addEventListener('animationstart', () => document.getAnimations().forEach(note), true);
        const sweep = (): void => {
            document.getAnimations().forEach(note);
            requestAnimationFrame(sweep);
        };
        requestAnimationFrame(sweep);
    });
}

function onBoard(page: Page, board: string): Promise<void> {
    return page.evaluate((b) => {
        (window as unknown as KeyframeSpy).__board = b;
    }, board);
}

/** Waits until the round intro of the round just opened (motion on, 900 ms) has gone. */
async function introGone(page: Page): Promise<void> {
    await expect(page.getByTestId('round-intro')).toHaveCount(0);
}

test.describe('stage 4', () => {
    test.describe('no tap lost', () => {
        // Covered by associations.spec.ts "with motion" > "Open field A2 clicked during the A1 flip opens too".
        // Covered by connections.spec.ts "motion on" > "the next left item clicked during the line draw still registers".
    });

    test.describe('checking state', () => {
        // Both covered by associations.spec.ts "with motion" > "with associations/open delayed 1500 ms the field is
        // aria-busy within 100 ms and opens when the answer arrives".
    });

    test.describe('wrong pick', () => {
        test('the shake moves the face and its lip together', async ({ page }) => {
            await register(page);
            await kickOff(page);
            await page.getByTestId('round-intro').waitFor({ state: 'visible', timeout: 10_000 });
            await page.keyboard.press('Shift');
            await introGone(page);
            await tab(page, 'Connections');
            await introGone(page);
            const title = ((await page.getByTestId('connections-title').textContent()) ?? '').trim();
            const set = DATA.connections.find((s) => s.title === title);
            expect(set, `Connections set "${title}"`).toBeTruthy();

            // Every frame from here on: the shaking tile's box (the lip is its ::before, as wide as the tile) and its
            // face's box, both with every transform applied.
            await page.evaluate(() => {
                const w = window as unknown as { __shake: { left: number; right: number }[] };
                w.__shake = [];
                const sample = (): void => {
                    const tile = document.querySelector('[data-testid="connections-left"] .kit-tile.fx-shake');
                    const face = tile?.querySelector('.kit-tile-front');
                    if (tile && face) {
                        const t = tile.getBoundingClientRect();
                        const f = face.getBoundingClientRect();
                        w.__shake.push({ left: f.left - t.left, right: t.right - f.right });
                    }
                    requestAnimationFrame(sample);
                };
                requestAnimationFrame(sample);
            });

            const left = page.getByTestId('connections-left');
            await left.getByRole('button').filter({ has: page.getByText(set!.pairs[1][0], { exact: true }) }).click();
            await page.getByTestId('connections-right').getByRole('button').filter({ has: page.getByText(set!.pairs[2][1], { exact: true }) }).click();
            await expect(left.getByTestId('connections-missed')).toHaveCount(1);
            await page.waitForTimeout(600);

            const frames = await page.evaluate(() => (window as unknown as { __shake: { left: number; right: number }[] }).__shake);
            expect(frames.length, 'frames sampled during the shake').toBeGreaterThanOrEqual(5);
            const apart = frames.filter((f) => Math.abs(f.left) > 1 || Math.abs(f.right) > 1);
            expect(apart, 'frames where the face is off its lip (px from the tile edges)').toEqual([]);
        });
    });

    test.describe('keyframes', () => {
        test('after each animated action every keyframe key is transform, opacity or timing', async ({ page }) => {
            test.setTimeout(180_000);
            await recordKeyframes(page);
            await register(page);
            await kickOff(page);

            // Longest Word: the letters land, tapped letters fly to their slots and back, No word ends the round.
            await onBoard(page, 'Longest Word');
            await page.getByTestId('round-intro').waitFor({ state: 'visible', timeout: 10_000 });
            await page.keyboard.press('Shift');
            await introGone(page);
            await boardLetters(page);
            const rack = page.getByRole('button', { name: /^Letter [A-Z]$/ });
            const slots = page.getByRole('button', { name: /^Remove letter [A-Z]$/ });
            await rack.nth(0).click();
            await rack.nth(1).click();
            await expect(slots).toHaveCount(2);
            await slots.nth(0).click();
            await expect(slots).toHaveCount(1);
            await page.getByTestId('dock').getByRole('button', { name: 'No word', exact: true }).click();
            await expect(status(page)).toHaveText('No points');

            // Connections: a right pick draws a line, a wrong pick shakes.
            await onBoard(page, 'Connections');
            await tab(page, 'Connections');
            await introGone(page);
            const title = ((await page.getByTestId('connections-title').textContent()) ?? '').trim();
            const set = DATA.connections.find((s) => s.title === title);
            expect(set, `Connections set "${title}"`).toBeTruthy();
            const pick = async (left: string, right: string): Promise<void> => {
                await page.getByTestId('connections-left').getByRole('button').filter({ has: page.getByText(left, { exact: true }) }).click();
                await page.getByTestId('connections-right').getByRole('button').filter({ has: page.getByText(right, { exact: true }) }).click();
            };
            await pick(set!.pairs[0][0], set!.pairs[0][1]);
            await expect(page.getByTestId('connections-left').getByTestId('connections-linked')).toHaveCount(1);
            await pick(set!.pairs[1][0], set!.pairs[2][1]);
            await expect(page.getByTestId('connections-left').getByTestId('connections-missed')).toHaveCount(1);

            // Quickfire: a right answer (points flight, the 2200 ms drain).
            await onBoard(page, 'Quickfire');
            await tab(page, 'Quickfire');
            await introGone(page);
            const q = await quickfireQuestion(page);
            await quickfireOption(page, q.options[q.answer]).click();
            await expect(status(page)).toHaveText('Right, +10');
            await expect(page.getByTestId('question').getByTestId('question-number')).toHaveText('Question 2 of 10', { timeout: 6000 });

            // Step by Step: the next card comes in and the worth rolls down; a wrong guess becomes a chip.
            await onBoard(page, 'Step by Step');
            await tab(page, 'Step by Step');
            await introGone(page);
            await expect(page.getByTestId('clue')).toHaveCount(1);
            await page.getByTestId('dock').getByRole('button', { name: 'Next step' }).click();
            await expect(page.getByTestId('clue')).toHaveCount(2);
            await page.getByLabel('Your guess').fill('Nobody At All');
            await page.getByTestId('dock').getByRole('button', { name: 'Guess' }).click();
            await expect(page.getByTestId('tried').last()).toHaveText('Nobody At All');

            // Associations: a field flips open, a solved column cascades.
            await onBoard(page, 'Associations');
            await tab(page, 'Associations');
            await introGone(page);
            await page.getByRole('button', { name: 'Open field A1' }).click();
            await expect(page.getByTestId('field-A1')).toHaveAttribute('data-state', 'open');
            const a1 = ((await page.getByTestId('field-A1').textContent()) ?? '').trim();
            const puzzle = DATA.associations.find((p) => p.columns[0].clues[0] === a1);
            expect(puzzle, `Associations puzzle with A1 "${a1}"`).toBeTruthy();
            await page.getByRole('button', { name: 'Guess column A', exact: true }).click();
            await page.getByTestId('dock').getByLabel('Column A', { exact: true }).fill(puzzle!.columns[0].answer);
            await page.getByRole('button', { name: 'Guess', exact: true }).click();
            for (const i of [1, 2, 3, 4]) await expect(page.getByTestId(`field-A${i}`)).toHaveAttribute('data-state', 'right');
            // Let the cascade and the flights finish.
            await page.waitForTimeout(1500);

            const records = await page.evaluate(() => (window as unknown as KeyframeSpy).__keyframes);
            const names = (board: string) => records.filter((r) => r.board === board).map((r) => r.name);
            // Each board's own motion was recorded, so the check below is not vacuous.
            expect(records.filter((r) => r.board === 'Longest Word' && r.kind === 'waapi').length, 'Longest Word letter flights').toBeGreaterThanOrEqual(3);
            expect(names('Connections').some((n) => n.startsWith('connections-draw')), 'Connections line draw').toBe(true);
            expect(names('Connections'), 'Connections shake').toContain('fx-shake');
            expect(records.filter((r) => r.board === 'Quickfire').length, 'Quickfire animations').toBeGreaterThan(0);
            expect(names('Step by Step').some((n) => n.startsWith('steps-card')), 'Step by Step card').toBe(true);
            expect(names('Associations').some((n) => n.startsWith('kit-tile-flip')), 'Associations flips').toBe(true);

            const ALLOWED = ['offset', 'computedOffset', 'easing', 'composite', 'transform', 'opacity'];
            const offending = records
                .map((r) => ({ ...r, keys: r.keys.filter((k) => !ALLOWED.includes(k)) }))
                .filter((r) => r.keys.length > 0)
                .map((r) => `${r.board}: ${r.kind} ${r.name || '(unnamed)'} animates ${r.keys.join(', ')}`);
            expect([...new Set(offending)], 'animations with keyframe keys other than transform, opacity or timing').toEqual([]);
        });
    });
});

/** A game of the fixtures (id 42) at this total, in progress, and the same game finished. */
function gameAt(total: number) {
    const game = total > 0 ? gameWithRoundsDone({ longest_word: 14, connections: total - 14 }) : gameWithRoundsDone({});
    expect(game.total).toBe(total);
    return { inProgress: game, finished: { ...game, status: 'finished', finished_at: '2026-11-28T14:24:20+00:00' } };
}

type CanvasSpy = { __canvases: number };

/**
 * Opens the game at `total` with this previous best (GET /api/me/stats, null with no finished game), finishes it from
 * the Full Time tab and waits for the final score. Returns the confetti chunk requests. canvas-confetti draws on a
 * `<canvas>` it adds to the page and removes when the burst has settled, so every canvas added is counted.
 */
async function finishGame(page: Page, total: number, best: number | null, extra: Stubs = {}): Promise<string[]> {
    const { inProgress, finished } = gameAt(total);
    await page.addInitScript(() => {
        const w = window as unknown as CanvasSpy;
        w.__canvases = 0;
        new MutationObserver((records) => {
            for (const r of records) {
                for (const n of r.addedNodes) {
                    if (n instanceof HTMLCanvasElement) w.__canvases++;
                    else if (n instanceof Element) w.__canvases += n.querySelectorAll('canvas').length;
                }
            }
        }).observe(document, { childList: true, subtree: true });
    });
    const chunks: string[] = [];
    page.on('request', (r) => {
        const path = new URL(r.url()).pathname;
        if (/confetti/.test(path)) chunks.push(path);
    });
    const unexpected = await stubApi(
        page,
        signedInStubs({
            'GET /api/games/current': { json: inProgress },
            'GET /api/me/stats': { json: { played: best === null ? 0 : 3, best, average: best === null ? null : best } },
            'POST /api/games/42/finish': { json: finished },
            ...extra,
        }),
    );
    const stats = page.waitForResponse((r) => new URL(r.url()).pathname === '/api/me/stats');
    await page.goto('/play');
    await stats;
    await page.getByTestId('round-intro').waitFor({ state: 'visible', timeout: 10_000 });
    await page.keyboard.press('Shift');
    await introGone(page);

    await page.getByRole('tab', { name: 'Full Time', exact: true }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Finish game' }).click();
    await expect(page.getByTestId('final-score')).toHaveText(outOf(total, 194));
    expect(unexpected, 'API calls the test did not stub').toEqual([]);
    return chunks;
}

const canvases = (page: Page) => page.evaluate(() => (window as unknown as CanvasSpy).__canvases);

/** Long enough for the confetti chunk to load and its canvas to be added, had the burst played (it takes < 300 ms). */
const CONFETTI_GRACE_MS = 1500;

test.describe('stage 5', () => {
    test.describe('confetti', () => {
        test('the first finished game with a total above 0 adds a canvas', async ({ page }) => {
            const chunks = await finishGame(page, 30, null);
            await expect.poll(() => canvases(page), 'canvases added').toBeGreaterThan(0);
            expect(chunks.length, 'the confetti chunk loads').toBeGreaterThan(0);
        });

        test('a game equal to the previous best adds a canvas', async ({ page }) => {
            await finishGame(page, 30, 30);
            await expect.poll(() => canvases(page), 'canvases added').toBeGreaterThan(0);
        });

        test('"Play again with new letters" removes the confetti within 300 ms', async ({ page }) => {
            // The new game takes a while to arrive: the confetti goes with the tap, not with the next game.
            const next = { ...fixture<Record<string, unknown>>('current-game.json'), id: 43 };
            await finishGame(page, 30, null, { 'POST /api/games': { json: next, delay: 800 } });
            await expect(page.locator('canvas'), 'the burst is on').toHaveCount(1);
            await page.evaluate(() => {
                const w = window as unknown as { __tapAt: number; __goneAt: number };
                w.__goneAt = 0;
                window.addEventListener('click', () => (w.__tapAt = performance.now()), true);
                new MutationObserver(() => {
                    if (!w.__goneAt && !document.querySelector('canvas')) w.__goneAt = performance.now();
                }).observe(document, { childList: true, subtree: true });
            });

            await page.getByRole('button', { name: 'Play again with new letters' }).click();
            await expect(page.locator('canvas')).toHaveCount(0);
            const { tapAt, goneAt } = await page.evaluate(() => {
                const w = window as unknown as { __tapAt: number; __goneAt: number };
                return { tapAt: w.__tapAt, goneAt: w.__goneAt };
            });
            expect(goneAt - tapAt, 'ms from the tap to the confetti canvas leaving').toBeLessThanOrEqual(300);

            // The next game opens on its first round with no confetti over it.
            await page.getByTestId('round-intro').waitFor({ state: 'visible', timeout: 10_000 });
            await expect(page.locator('canvas')).toHaveCount(0);
        });

        test('a finished game with a total of 0 adds no canvas', async ({ page }) => {
            const chunks = await finishGame(page, 0, null);
            await page.waitForTimeout(CONFETTI_GRACE_MS);
            expect(await canvases(page), 'canvases added').toBe(0);
            expect(chunks, 'confetti chunk requests').toEqual([]);
        });

        test('a later game below the previous best adds no canvas', async ({ page }) => {
            const chunks = await finishGame(page, 30, 164);
            await page.waitForTimeout(CONFETTI_GRACE_MS);
            expect(await canvases(page), 'canvases added').toBe(0);
            expect(chunks, 'confetti chunk requests').toEqual([]);
        });

        test('leaving Full Time and coming back shows the final score at once, with no second burst', async ({ page }) => {
            await finishGame(page, 30, null);
            await expect.poll(() => canvases(page), 'canvases added by the burst').toBeGreaterThan(0);

            await page.getByRole('tab', { name: 'Longest Word', exact: true }).click();
            await expect(page.getByTestId('final-score')).toHaveCount(0);
            const before = await canvases(page);
            // Every text the final score shows from here on: a roll-up would start it at 0.
            await page.evaluate(() => {
                const w = window as unknown as { __scores: string[] };
                w.__scores = [];
                new MutationObserver(() => {
                    const el = document.querySelector('[data-testid="final-score"]');
                    const text = (el?.textContent ?? '').replace(/\s+/g, ' ').trim();
                    if (text && w.__scores[w.__scores.length - 1] !== text) w.__scores.push(text);
                }).observe(document, { childList: true, subtree: true, characterData: true });
            });

            await page.getByRole('tab', { name: 'Full Time', exact: true }).click();
            await expect(page.getByTestId('final-score')).toHaveText(outOf(30, 194));
            await page.waitForTimeout(CONFETTI_GRACE_MS);
            const scores = await page.evaluate(() => (window as unknown as { __scores: string[] }).__scores);
            expect(scores, 'the final score texts after coming back').toEqual(['30 / 194']);
            expect(await canvases(page), 'canvases added after coming back').toBe(before);
        });

        test.describe('when the previous best could not be read', () => {
            test.use({ allowProblems: [{ method: 'GET', path: '/api/me/stats', status: 500 }] });

            test('a finished game with a total above 0 adds no canvas', async ({ page }) => {
                const chunks = await finishGame(page, 30, null, { 'GET /api/me/stats': { status: 500, json: { message: 'Server Error' } } });
                await page.waitForTimeout(CONFETTI_GRACE_MS);
                expect(await canvases(page), 'canvases added').toBe(0);
                expect(chunks, 'confetti chunk requests').toEqual([]);
            });
        });
    });

    test.describe('haptics', () => {
        // Covered by fx.spec.ts "where the browser has no AudioContext or no vibration" > "a right answer vibrates once,
        // a wrong one in its own pattern, a finished round and the final more" (a navigator.vibrate stub on game events).
        // Covered by fx.spec.ts "where the browser has no AudioContext or no vibration" > "with navigator.vibrate
        // deleted a game event raises no page error".
    });
});

/** The single Quickfire play of the fixtures (single-game.json) at this total, in progress (round still open), and the same finished. */
function singleAt(total: number) {
    const game = fixture<{ id: number; total: number; max: number; rounds: { quickfire: { score: number } } }>('single-game.json');
    game.rounds.quickfire.score = total;
    game.total = total;
    return { inProgress: game, finished: { ...game, status: 'finished', finished_at: '2026-11-28T14:24:20+00:00' } };
}

/**
 * The single-play version of finishGame: opens the single Quickfire play at `total` on /games/quickfire/play with this
 * previous best of the game (GET /api/single-games/quickfire `.best`, null with no finished single play), finishes it
 * from the Full Time tab and waits for the final score. The match best of signedInStubs (me-stats.json, 164) stays
 * in place: a single play is measured against its own game only.
 */
async function finishSingle(page: Page, total: number, best: number | null): Promise<string[]> {
    const { inProgress, finished } = singleAt(total);
    await page.addInitScript(() => {
        const w = window as unknown as CanvasSpy;
        w.__canvases = 0;
        new MutationObserver((records) => {
            for (const r of records) {
                for (const n of r.addedNodes) {
                    if (n instanceof HTMLCanvasElement) w.__canvases++;
                    else if (n instanceof Element) w.__canvases += n.querySelectorAll('canvas').length;
                }
            }
        }).observe(document, { childList: true, subtree: true });
    });
    const chunks: string[] = [];
    page.on('request', (r) => {
        const path = new URL(r.url()).pathname;
        if (/confetti/.test(path)) chunks.push(path);
    });
    const stats = {
        ...fixture<Record<string, unknown>>('single-game-stats.json'),
        played: best === null ? 0 : 3,
        best,
        average: best,
        history: best === null ? [] : [{ id: 49, score: best, max: inProgress.max, finished_at: '2026-11-28T18:02:41+00:00' }],
        in_progress: true,
    };
    const unexpected = await stubApi(
        page,
        signedInStubs({
            'GET /api/single-games/quickfire/current': { json: inProgress },
            'GET /api/single-games/quickfire': { json: stats },
            [`POST /api/games/${inProgress.id}/finish`]: { json: finished },
        }),
    );
    const read = page.waitForResponse((r) => new URL(r.url()).pathname === '/api/single-games/quickfire');
    await page.goto('/games/quickfire/play');
    await read;
    await page.getByTestId('round-intro').waitFor({ state: 'visible', timeout: 10_000 });
    await page.keyboard.press('Shift');
    await introGone(page);

    await page.getByRole('tab', { name: 'Full Time', exact: true }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Finish game' }).click();
    await expect(page.getByTestId('final-score')).toHaveText(outOf(total, inProgress.max));
    expect(unexpected, 'API calls the test did not stub').toEqual([]);
    return chunks;
}

test.describe('issue #25', () => {
    test.describe('confetti on a single play, against the game’s own best', () => {
        test('the first single play of the game with a total above 0 adds a canvas', async ({ page }) => {
            const chunks = await finishSingle(page, 30, null);
            await expect.poll(() => canvases(page), 'canvases added').toBeGreaterThan(0);
            expect(chunks.length, 'the confetti chunk loads').toBeGreaterThan(0);
        });

        test('a single play equal to the game’s best adds a canvas, though the match best is higher', async ({ page }) => {
            await finishSingle(page, 30, 30);
            await expect.poll(() => canvases(page), 'canvases added').toBeGreaterThan(0);
        });

        test('a single play below the game’s best adds no canvas', async ({ page }) => {
            const chunks = await finishSingle(page, 30, 70);
            await page.waitForTimeout(CONFETTI_GRACE_MS);
            expect(await canvases(page), 'canvases added').toBe(0);
            expect(chunks, 'confetti chunk requests').toEqual([]);
        });

        test('a single play with a total of 0 adds no canvas', async ({ page }) => {
            const chunks = await finishSingle(page, 0, null);
            await page.waitForTimeout(CONFETTI_GRACE_MS);
            expect(await canvases(page), 'canvases added').toBe(0);
            expect(chunks, 'confetti chunk requests').toEqual([]);
        });
    });
});
