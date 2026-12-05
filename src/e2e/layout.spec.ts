import type { Locator, Page } from '@playwright/test';
import {
    battleStubs,
    boardLetters,
    associationsPuzzle,
    BATTLE,
    bestWord,
    currentRound,
    DATA,
    expect,
    expectGameLoaded,
    fixture,
    gameWithRoundsDone,
    GUEST,
    guessAssociation,
    inviteStub,
    kickOff,
    playConnections,
    playQuickfire,
    quickfireOption,
    quickfireQuestion,
    register,
    signedInStubs,
    singlePlayLink,
    startSingle,
    status,
    stepGuess,
    stepPuzzle,
    stubApi,
    stubInstallPrompt,
    tab,
    test,
    type Content,
    type StepPuzzle,
    type Stub,
    type Stubs,
} from './support';

// Layout checks for issue #13, chromium project only (the config keeps this file out of mobile). Each viewport sets
// its own size; below 768 px the page gets touch. The stage 2 and 3 tests run on a stubbed API (src/e2e/fixtures);
// the stage 4 tests (the rebuilt boards) play the real API.

const VIEWPORTS = [
    { width: 360, height: 640 },
    { width: 390, height: 844 },
    { width: 768, height: 1024 },
    { width: 1280, height: 800 },
];

function size(v: { width: number; height: number }): string {
    return `${v.width}x${v.height}`;
}

function viewport(v: { width: number; height: number }) {
    return { viewport: v, hasTouch: v.width < 768 };
}

/** Every screen the app shell wraps (and the two guest pages), with the stubs it reads and what shows when it is ready. */
const SCREENS: { name: string; path: string; guest?: boolean; ready: (page: Page) => Locator }[] = [
    { name: 'Home', path: '/', ready: (page) => page.getByRole('link', { name: 'Continue match' }) },
    { name: 'Leaderboard', path: '/leaderboard', ready: (page) => page.getByTestId('leaderboard-row').first() },
    {
        name: 'My games',
        path: '/history',
        // The page's section once both of its reads are in: the list of games and "Your stats".
        ready: (page) =>
            page
                .locator('section', { has: page.getByTestId('game-card') })
                .filter({ has: page.getByTestId('game-stat-associations') })
                .first(),
    },
    { name: 'Games', path: '/games', ready: (page) => singlePlayLink(page, 'associations') },
    { name: 'Quickfire game page', path: '/games/quickfire', ready: (page) => page.getByTestId('single-history-row').first() },
    { name: 'Account', path: '/account', ready: (page) => page.getByRole('heading', { name: 'Account', level: 1 }) },
    { name: 'Friends', path: '/friends', ready: (page) => page.getByRole('tab', { name: 'Friends', exact: true }) },
    { name: 'Log in', path: '/login', guest: true, ready: (page) => page.getByRole('heading', { name: 'Log in' }) },
    { name: 'Register', path: '/register', guest: true, ready: (page) => page.getByRole('heading', { name: 'Create an account' }) },
    { name: 'Privacy policy', path: '/privacy', guest: true, ready: (page) => page.getByRole('heading', { name: 'Privacy policy', level: 1 }) },
    { name: 'Terms of service', path: '/terms', guest: true, ready: (page) => page.getByRole('heading', { name: 'Terms of service', level: 1 }) },
];

/** Opens a screen with a stubbed API (a signed-in player with a game in progress, or a guest) and waits until it shows. */
async function openScreen(page: Page, screen: (typeof SCREENS)[number]): Promise<void> {
    await stubApi(page, screen.guest ? { 'GET /api/auth/me': GUEST } : signedInStubs());
    await page.goto(screen.path);
    await expect(screen.ready(page)).toBeVisible();
    await expect(page.getByTestId('loading')).toHaveCount(0);
    // Every screen but the guest pages sits in the app shell and its nav.
    if (!screen.guest) await expect(page.getByTestId('app-nav')).toBeVisible();
}

/** The signed-in app opened on /play (the match, no app shell below 1024 px). */
async function openMatch(page: Page): Promise<void> {
    await stubApi(page, signedInStubs());
    await page.goto('/play');
    await expectGameLoaded(page);
}

/** Opens the "New game" confirm on Home (a game is in progress) and returns the dialog. */
async function openConfirm(page: Page): Promise<Locator> {
    await openScreen(page, SCREENS[0]);
    await page.getByRole('button', { name: 'New game' }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toContainText('Start a new game?');
    return dialog;
}

/** The three icon buttons of each stubbed friend row (fixtures/friends.json) show, each at least 48x48 and on the page. */
async function expectFriendButtons(page: Page): Promise<void> {
    const width = page.viewportSize()!.width;
    for (const friend of ['Alex Winger', 'Jo Striker']) {
        for (const name of [`Battle ${friend}`, `Battle history with ${friend}`, `Remove ${friend}`]) {
            const button = page.getByRole('button', { name, exact: true });
            await expect(button).toBeVisible();
            const box = (await button.boundingBox())!;
            expect(box.width, `${name}: width`).toBeGreaterThanOrEqual(48);
            expect(box.height, `${name}: height`).toBeGreaterThanOrEqual(48);
            expect(box.x + box.width, `${name}: right edge`).toBeLessThanOrEqual(width + 0.5);
        }
    }
}

/** The smallest size of the targets that `selector` matches, where it is not smallTargets' `min` x `min`. */
interface TargetFloor {
    selector: string;
    width: number;
    height: number;
}

/**
 * Buttons, links, inputs and tabs on the page that are smaller than `min` x `min` (or than the floor of the first of
 * `floors` that matches them), described for the failure message.
 */
async function smallTargets(page: Page, min = 44, floors: TargetFloor[] = []): Promise<string[]> {
    return page.evaluate(({ min, floors }) => {
        const found: string[] = [];
        for (const el of document.querySelectorAll<HTMLElement>('button, a[href], input, [role="tab"]')) {
            const style = getComputedStyle(el);
            if (style.display === 'none' || style.visibility === 'hidden') continue;
            const input = el instanceof HTMLInputElement ? el : null;
            if (input && input.type === 'hidden') continue;
            // A checkbox or radio is tapped through its label when it has one: the label is the target.
            const target = input && (input.type === 'checkbox' || input.type === 'radio') ? (input.closest('label') ?? el) : el;
            const box = target.getBoundingClientRect();
            if (box.width === 0 || box.height === 0) continue;
            const floor = floors.find((f) => el.matches(f.selector)) ?? { width: min, height: min };
            if (box.width < floor.width || box.height < floor.height) {
                const label = el.getAttribute('aria-label') ?? el.textContent?.trim().slice(0, 30) ?? '';
                found.push(`${el.tagName.toLowerCase()} "${label}" ${Math.round(box.width)}x${Math.round(box.height)}`);
            }
        }
        return found;
    }, { min, floors });
}

test.describe('stage 2', () => {
    for (const v of VIEWPORTS) {
        test.describe(size(v), () => {
            test.use(viewport(v));

            for (const screen of SCREENS) {
                test(`${screen.name}: no horizontal overflow (scrollWidth <= innerWidth)`, async ({ page }) => {
                    await openScreen(page, screen);
                    const widths = await page.evaluate(() => ({ scroll: document.documentElement.scrollWidth, inner: window.innerWidth }));
                    expect(widths.scroll, `scrollWidth of ${screen.name}`).toBeLessThanOrEqual(widths.inner);
                });

                test(`${screen.name}: every visible button, link, input and tab is at least 44x44`, async ({ page }) => {
                    await openScreen(page, screen);
                    expect(await smallTargets(page), `targets under 44x44 on ${screen.name}`).toEqual([]);
                });
            }
        });
    }

    test.describe('360x640', () => {
        test.use(viewport({ width: 360, height: 640 }));

        test('the bottom bar holds six links, each at least 48 px high and 44 px wide, with no page scroll', async ({ page }) => {
            await openScreen(page, SCREENS[0]);
            const links = page.getByTestId('app-nav').getByRole('link');
            await expect(links).toHaveCount(6);
            for (const link of await links.all()) {
                const box = (await link.boundingBox())!;
                const name = (await link.textContent())?.trim();
                expect(box.height, `${name}: height`).toBeGreaterThanOrEqual(48);
                expect(box.width, `${name}: width`).toBeGreaterThanOrEqual(44);
                expect(box.x, `${name}: left edge`).toBeGreaterThanOrEqual(0);
                expect(box.x + box.width, `${name}: right edge`).toBeLessThanOrEqual(360 + 0.5);
            }
            const widths = await page.evaluate(() => ({ scroll: document.documentElement.scrollWidth, inner: window.innerWidth }));
            expect(widths.scroll).toBeLessThanOrEqual(widths.inner);
        });

        test('Friends, Requests tab: no horizontal overflow, every button and input at least 48x48', async ({ page }) => {
            await openScreen(page, SCREENS.find((s) => s.path === '/friends')!);
            const requests = page.getByRole('tab', { name: 'Requests', exact: true });
            await requests.click();
            await expect(requests).toHaveAttribute('aria-selected', 'true');
            await expect(page.getByLabel('Email or player id')).toBeVisible();
            await expect(page.getByRole('button', { name: 'Accept' })).toBeVisible();
            const widths = await page.evaluate(() => ({ scroll: document.documentElement.scrollWidth, inner: window.innerWidth }));
            expect(widths.scroll, 'scrollWidth of the Requests tab').toBeLessThanOrEqual(widths.inner);
            // The nav's links are checked above (44 px wide is all six can get at 360 px); here the page's own controls.
            const small = (await smallTargets(page, 48)).filter((t) => !t.startsWith('a '));
            expect(small, 'targets under 48x48 on the Requests tab').toEqual([]);
        });

        test('Friends, Friends tab: every button at least 48x48', async ({ page }) => {
            await openScreen(page, SCREENS.find((s) => s.path === '/friends')!);
            await expectFriendButtons(page);
            const small = (await smallTargets(page, 48)).filter((t) => !t.startsWith('a '));
            expect(small, 'targets under 48x48 on the Friends tab').toEqual([]);
        });
    });

    test.describe('1280x800', () => {
        test.use(viewport({ width: 1280, height: 800 }));

        test('Friends, Friends tab: no horizontal overflow, every button at least 48x48', async ({ page }) => {
            await openScreen(page, SCREENS.find((s) => s.path === '/friends')!);
            await expectFriendButtons(page);
            const widths = await page.evaluate(() => ({ scroll: document.documentElement.scrollWidth, inner: window.innerWidth }));
            expect(widths.scroll, 'scrollWidth of the Friends tab').toBeLessThanOrEqual(widths.inner);
            const small = (await smallTargets(page, 48)).filter((t) => !t.startsWith('a '));
            expect(small, 'targets under 48x48 on the Friends tab').toEqual([]);
        });
    });

    test.describe('390x844', () => {
        test.use(viewport({ width: 390, height: 844 }));

        for (const path of ['/', '/leaderboard', '/history']) {
            test(`app-nav touches the bottom edge on ${path}`, async ({ page }) => {
                await openScreen(page, SCREENS.find((s) => s.path === path)!);
                const nav = page.getByTestId('app-nav');
                await expect(nav).toBeVisible();
                const box = (await nav.boundingBox())!;
                const innerHeight = await page.evaluate(() => window.innerHeight);
                expect(box.y + box.height, 'bottom of app-nav').toBeGreaterThanOrEqual(innerHeight - 1);
                expect(box.y + box.height, 'bottom of app-nav').toBeLessThanOrEqual(innerHeight + 1);
                // A bar across the screen, below the content: wide, not tall.
                expect(box.width).toBeGreaterThanOrEqual(390 - 1);
                expect(box.height).toBeLessThan(box.width);
            });
        }

        test('app-nav is hidden on /play', async ({ page }) => {
            // The nav exists on Home (bottom bar), and only the match hides it.
            await openScreen(page, SCREENS[0]);
            await expect(page.getByTestId('app-nav')).toBeVisible();
            await openMatch(page);
            await expect(page.getByTestId('app-nav')).toBeHidden();
        });

        test('the confirm sheet spans the bottom', async ({ page }) => {
            const dialog = await openConfirm(page);
            // The sheet slides or fades in; wait for it to settle at the bottom edge.
            await expect
                .poll(async () => {
                    const box = (await dialog.boundingBox())!;
                    const innerHeight = await page.evaluate(() => window.innerHeight);
                    const gap = { bottom: innerHeight - (box.y + box.height), left: box.x, right: 390 - (box.x + box.width) };
                    return Object.values(gap).every((px) => Math.abs(px) <= 1);
                })
                .toBe(true);
        });
    });

    test.describe('1280x800', () => {
        test.use(viewport({ width: 1280, height: 800 }));

        test('app-nav is the left rail', async ({ page }) => {
            await openScreen(page, SCREENS[0]);
            const nav = page.getByTestId('app-nav');
            await expect(nav).toBeVisible();
            const box = (await nav.boundingBox())!;
            expect(box.x, 'left edge of app-nav').toBeLessThanOrEqual(1);
            expect(box.height, 'a rail is taller than wide').toBeGreaterThan(box.width);
            expect(box.width, 'a rail leaves room for the page').toBeLessThan(400);
            // The rail stays on the match too.
            await openMatch(page);
            await expect(page.getByTestId('app-nav')).toBeVisible();
            expect((await page.getByTestId('app-nav').boundingBox())!.x).toBeLessThanOrEqual(1);
        });

        test('the confirm sheet is centred', async ({ page }) => {
            const dialog = await openConfirm(page);
            await expect
                .poll(async () => {
                    const box = (await dialog.boundingBox())!;
                    const viewportSize = await page.evaluate(() => ({ w: window.innerWidth, h: window.innerHeight }));
                    return (
                        Math.abs(box.x + box.width / 2 - viewportSize.w / 2) <= 2 &&
                        Math.abs(box.y + box.height / 2 - viewportSize.h / 2) <= 2 &&
                        box.width < viewportSize.w - 100
                    );
                })
                .toBe(true);
        });
    });
});

/** The match opened on /play with the stubbed API of a signed-in player; `game` replaces the game in progress. */
async function openMatchWith(page: Page, game?: unknown): Promise<void> {
    await stubApi(page, signedInStubs(game ? { 'GET /api/games/current': { json: game } } : {}));
    await page.goto('/play');
    await expectGameLoaded(page);
    await expect(page.getByTestId('stage')).toBeVisible();
}

// Friends (issue #36), a new player on the real API: the cards of both tabs fill the page column, as wide as the
// tablist and on its left edge, as Account's cards do.
test.describe('Friends cards', () => {
    for (const v of [
        { width: 390, height: 844 },
        { width: 1280, height: 800 },
    ]) {
        test.describe(size(v), () => {
            test.use(viewport(v));

            test('every card on both tabs is as wide as the tablist and starts at its left edge', async ({ page }) => {
                await register(page);
                await page.goto('/friends');
                await expect(page.getByText('No friends yet. Send a request from Requests.')).toBeVisible();
                const list = await boxOf(page.getByRole('tablist', { name: 'Friends' }), 'tablist');
                const problems: string[] = [];
                const check = async (name: string, card: Locator): Promise<void> => {
                    await expect(card).toBeVisible();
                    const box = await boxOf(card, name);
                    if (Math.abs(box.width - list.width) > 1 || Math.abs(box.x - list.x) > 1) {
                        problems.push(`${name} ${describeBox(box)}, tablist ${describeBox(list)}`);
                    }
                };

                await check('Friends panel', page.getByRole('tabpanel', { name: 'Friends', exact: true }));

                await page.getByRole('tab', { name: 'Requests', exact: true }).click();
                await expect(page.getByText('No incoming requests.')).toBeVisible();
                await expect(page.getByText('No outgoing requests.')).toBeVisible();
                await check('Send form', page.locator('form').filter({ has: page.getByLabel('Email or player id') }));
                await check('Incoming', page.getByRole('region', { name: 'Incoming' }));
                await check('Outgoing', page.getByRole('region', { name: 'Outgoing' }));

                expect(problems, 'cards not as wide as the tablist').toEqual([]);
            });
        });
    }
});

// Install app (issue #63) on Home and Account, shown by a stubbed beforeinstallprompt: a real button of at least 48x48
// that keeps the page inside the viewport.
test.describe('Install app', () => {
    for (const v of [
        { width: 360, height: 640 },
        { width: 1280, height: 800 },
    ]) {
        test.describe(size(v), () => {
            test.use(viewport(v));

            for (const screen of SCREENS.filter((s) => s.name === 'Home' || s.name === 'Account')) {
                test(`${screen.name}: the button is at least 48x48, every target at least 44x44, no horizontal overflow`, async ({ page }) => {
                    const install = await stubInstallPrompt(page);
                    await openScreen(page, screen);
                    await install.fire();
                    const button = page.getByRole('button', { name: 'Install app' });
                    await expect(button).toBeVisible();
                    await button.scrollIntoViewIfNeeded();
                    const box = await boxOf(button, 'Install app');
                    expect(await button.evaluate((el) => el.tagName)).toBe('BUTTON');
                    expect(box.width, `Install app ${describeBox(box)}: width`).toBeGreaterThanOrEqual(48);
                    expect(box.height, `Install app ${describeBox(box)}: height`).toBeGreaterThanOrEqual(48);
                    expect(box.x, `Install app ${describeBox(box)}: left edge`).toBeGreaterThanOrEqual(0);
                    expect(box.x + box.width, `Install app ${describeBox(box)}: right edge`).toBeLessThanOrEqual(v.width);
                    expect(await smallTargets(page), `targets under 44x44 on ${screen.name}`).toEqual([]);
                    const widths = await page.evaluate(() => ({ scroll: document.documentElement.scrollWidth, inner: window.innerWidth }));
                    expect(widths.scroll, `scrollWidth of ${screen.name}`).toBeLessThanOrEqual(widths.inner);
                });
            }
        });
    }
});

// "Your stats" on My games (issue #52), stubbed (fixtures/me-stats.json): one row per game and the histogram of match
// scores, inside the page's width with no text cut.
test.describe('Your stats on My games', () => {
    for (const v of VIEWPORTS) {
        test.describe(size(v), () => {
            test.use(viewport(v));

            test('every row is at least 48 px high with its texts uncut, the rows and the histogram fit the width', async ({ page }) => {
                await openScreen(page, SCREENS.find((s) => s.path === '/history')!);
                await page.evaluate(() => document.fonts.ready.then(() => undefined));
                const problems: string[] = [];
                const inWidth = (what: string, b: Box): void => {
                    if (b.x < -0.5 || b.x + b.width > v.width + 0.5) problems.push(`${what} ${describeBox(b)}: outside the width`);
                };

                for (const key of ['longest_word', 'connections', 'quickfire', 'steps', 'associations']) {
                    const row = page.getByTestId(`game-stat-${key}`);
                    const box = await boxOf(row, `game-stat-${key}`);
                    inWidth(key, box);
                    if (box.height < 47.5) problems.push(`${key} ${describeBox(box)}: under 48 px high`);
                    // The row itself and its three texts (title, plays, accuracy).
                    const cut = await row.evaluate((el) => {
                        const texts = Array.from(el.querySelectorAll<HTMLElement>('span'));
                        return {
                            texts: texts.length,
                            cut: [el as HTMLElement, ...texts].filter((t) => t.scrollWidth > t.clientWidth).map((t) => t.textContent?.trim() ?? ''),
                        };
                    });
                    expect(cut.texts, `${key}: texts in the row`).toBe(3);
                    for (const text of cut.cut) problems.push(`${key}: "${text}" is cut`);
                }

                const histogram = await boxOf(page.getByTestId('my-histogram'), 'my-histogram');
                inWidth('my-histogram', histogram);
                expect(histogram.height, 'my-histogram: height').toBeGreaterThan(0);

                expect(problems, 'Your stats').toEqual([]);
                const widths = await page.evaluate(() => ({ scroll: document.documentElement.scrollWidth, inner: window.innerWidth }));
                expect(widths.scroll, 'scrollWidth of My games').toBeLessThanOrEqual(widths.inner);
            });
        });
    }
});

test.describe('stage 3', () => {
    test.describe('390x844', () => {
        test.use(viewport({ width: 390, height: 844 }));

        test('the stage, the board and the dock are inside the viewport', async ({ page }) => {
            await openMatchWith(page);
            const inner = await page.evaluate(() => ({ w: window.innerWidth, h: window.innerHeight }));
            await expect(page.getByTestId('dock')).toBeVisible();

            const stage = (await page.getByTestId('stage').boundingBox())!;
            expect(stage.x, 'stage left').toBeGreaterThanOrEqual(0);
            expect(stage.x + stage.width, 'stage right').toBeLessThanOrEqual(inner.w);
            expect(stage.y, 'stage top').toBeGreaterThanOrEqual(0);
            expect(stage.y + stage.height, 'stage bottom').toBeLessThanOrEqual(inner.h);

            const board = (await page.getByTestId('board').boundingBox())!;
            expect(board.x, 'board left').toBeGreaterThanOrEqual(0);
            expect(board.x + board.width, 'board right').toBeLessThanOrEqual(inner.w);
            expect(board.y, 'board top').toBeGreaterThanOrEqual(0);

            const dock = (await page.getByTestId('dock').boundingBox())!;
            expect(dock.y + dock.height, 'dock bottom').toBeLessThanOrEqual(inner.h);
            expect(dock.y, 'the dock sits below the stage').toBeGreaterThanOrEqual(stage.y + stage.height - 1);
        });
    });

    for (const v of [
        { width: 390, height: 560 },
        { width: 844, height: 390 },
    ]) {
        test.describe(`${size(v)} HUD fold`, () => {
            test.use(viewport(v));

            test('ScoreBug and RoundRail are on one row', async ({ page }) => {
                await openMatchWith(page);
                // "Tops equal" means one row: the two boxes share their vertical middle (a stacked HUD does not).
                const bug = (await page.getByTestId('player-name').boundingBox())!;
                const rail = (await page.getByRole('tablist').boundingBox())!;
                const bugMiddle = bug.y + bug.height / 2;
                const railMiddle = rail.y + rail.height / 2;
                expect(bugMiddle, 'ScoreBug middle is within the rail').toBeGreaterThanOrEqual(rail.y);
                expect(bugMiddle, 'ScoreBug middle is within the rail').toBeLessThanOrEqual(rail.y + rail.height);
                expect(railMiddle, 'rail middle is within the ScoreBug row').toBeGreaterThanOrEqual(bug.y - 8);
                expect(railMiddle, 'rail middle is within the ScoreBug row').toBeLessThanOrEqual(bug.y + bug.height + 8);
            });

            test('the stage scrolls inside itself, the document does not', async ({ page }) => {
                // Connections is the tallest old board: eight items a side at 48 px. The stage's scroller holds the
                // board and then the dock (#73).
                await openMatchWith(page);
                await tab(page, 'Connections');
                await expect(page.getByTestId('connections-title')).toBeVisible();

                const scroller = await stageScroll(page);
                await expect(scroller.getByTestId('stage'), 'the board is in the scroller').toHaveCount(1);
                await expect(scroller.getByTestId('dock'), 'the dock is in the scroller, after the board').toHaveCount(1);
                const metrics = await scroller.evaluate((el) => ({
                    scroll: el.scrollHeight,
                    client: el.clientHeight,
                    overflowY: getComputedStyle(el).overflowY,
                }));
                expect(metrics.scroll, 'the board and the dock are taller than the scroller').toBeGreaterThan(metrics.client);
                expect(['auto', 'scroll']).toContain(metrics.overflowY);
                const scrolled = await scroller.evaluate((el) => {
                    el.scrollTop = 80;
                    return el.scrollTop;
                });
                expect(scrolled, 'scrollTop after scrolling it').toBeGreaterThan(0);
                const page_ = await page.evaluate(() => ({ y: window.scrollY, scroll: document.documentElement.scrollHeight, inner: window.innerHeight }));
                expect(page_.y, 'document scroll position').toBe(0);
                expect(page_.scroll, 'document scrollHeight').toBeLessThanOrEqual(page_.inner);
            });

            test('the dock is visible, inside the viewport', async ({ page }) => {
                await openMatchWith(page);
                await tab(page, 'Connections');
                const dock = page.getByTestId('dock');
                await expect(dock).toBeVisible();
                await scrollStage(page, 'end');
                const box = (await dock.boundingBox())!;
                const innerHeight = await page.evaluate(() => window.innerHeight);
                expect(box.y, 'dock top').toBeGreaterThanOrEqual(0);
                expect(box.y + box.height, 'dock bottom').toBeLessThanOrEqual(innerHeight);
                expect(await coverProblems(dock, 'dock'), 'the dock scrolled into view').toEqual([]);
            });
        });
    }

    test.describe('1280x800', () => {
        test.use(viewport({ width: 1280, height: 800 }));

        test('round-list, board and side-panel are visible side by side', async ({ page }) => {
            await openMatchWith(page);
            const list = page.getByTestId('round-list');
            const board = page.getByTestId('board');
            const side = page.getByTestId('side-panel');
            await expect(list).toBeVisible();
            await expect(board).toBeVisible();
            await expect(side).toBeVisible();

            const [l, b, s] = [(await list.boundingBox())!, (await board.boundingBox())!, (await side.boundingBox())!];
            expect(l.x + l.width, 'round list ends before the board').toBeLessThanOrEqual(b.x + 1);
            expect(b.x + b.width, 'board ends before the side panel').toBeLessThanOrEqual(s.x + 1);
            // One row of three: every pair shares some height.
            for (const [a, c] of [[l, b], [b, s]]) {
                expect(Math.min(a.y + a.height, c.y + c.height), 'columns share their height').toBeGreaterThan(Math.max(a.y, c.y));
            }
            // One tablist is on screen: the list's (the phone rail is not shown at this width).
            await expect(page.getByRole('tablist')).toHaveCount(1);
            await expect(list.getByRole('tab')).toHaveCount(6);
        });

        test('the round list shows the scores of finished rounds', async ({ page }) => {
            await openMatchWith(page, gameWithRoundsDone({ longest_word: 14, connections: 12 }));
            const list = page.getByTestId('round-list');
            await expect(list.getByTestId('pip-score')).toHaveText(['14', '12']);
            await expect(list.getByRole('tab', { name: 'Longest Word', exact: true })).toContainText('24');
            await expect(list.getByRole('tab', { name: 'Quickfire', exact: true })).toContainText('100');
        });

        test('the side panel shows the rule and the top of the leaderboard', async ({ page }) => {
            await openMatchWith(page);
            const side = page.getByTestId('side-panel');
            await expect(side).toContainText('Stop the 12 letters, then make the longest footballer, club or football word you can in 60 seconds.');
            // The rule is shown here, not on the board; there is no Rules button on a wide screen.
            await expect(page.getByTestId('board')).not.toContainText('Stop the 12 letters');
            await expect(page.getByRole('button', { name: 'Rules' })).toHaveCount(0);

            // The first five of /api/leaderboard (fixtures), not the sixth.
            const names = fixture<{ data: { name: string }[] }>('leaderboard.json').data.map((row) => row.name);
            for (const name of names.slice(0, 5)) await expect(side, name).toContainText(name);
            await expect(side).not.toContainText(names[5]);
        });
    });
});

// Stage 4 plays the real API (a new account per test): the boards' states come from real moves.

type Box = { x: number; y: number; width: number; height: number };

function describeBox(b: Box): string {
    return `${Math.round(b.x)},${Math.round(b.y)} ${Math.round(b.width)}x${Math.round(b.height)}`;
}

async function boxOf(locator: Locator, what: string): Promise<Box> {
    const b = await locator.boundingBox();
    expect(b, `${what} has a box`).not.toBeNull();
    return b!;
}

/** Two animation frames: whatever a focus or a click changed in the layout has been laid out. */
async function settle(page: Page): Promise<void> {
    await page.evaluate(() => new Promise<void>((done) => requestAnimationFrame(() => requestAnimationFrame(() => done()))));
}

// The dock follows the board (#73): under the HUD one scroller (`stage-scroll`) holds the board and then the dock.

/** The scroller under the HUD, once it is there. */
async function stageScroll(page: Page): Promise<Locator> {
    const scroller = page.getByTestId('stage-scroll');
    await expect(scroller, 'the scroller under the HUD').toHaveCount(1);
    return scroller;
}

/** Scrolls the stage's scroller (`'end'`: as far as it goes) and returns where it was before. */
async function scrollStage(page: Page, to: number | 'end'): Promise<number> {
    const before = await (await stageScroll(page)).evaluate((el, to) => {
        const was = el.scrollTop;
        el.scrollTop = to === 'end' ? el.scrollHeight : to;
        return was;
    }, to);
    await settle(page);
    return before;
}

/** The box of `locator` with y counted from the top of the scroller's content: scrolling does not change it. */
async function boxInScroll(page: Page, locator: Locator, what: string): Promise<Box> {
    const box = await boxOf(locator, what);
    const top = await (await stageScroll(page)).evaluate((el) => el.scrollTop);
    return { ...box, y: box.y + top };
}

/**
 * The height of what the dock holds beyond what the stage keeps free for it: the tried chip row and an open input
 * sheet, each with the dock's row gap. The scroller may grow by this much over a board that fits.
 */
async function dockExtra(page: Page): Promise<number> {
    return page.getByTestId('dock').evaluate((dock) => {
        const gap = parseFloat(getComputedStyle(dock).rowGap) || 0;
        let extra = 0;
        for (const el of dock.querySelectorAll<HTMLElement>('#dock-tried, .kit-answer--sheet')) {
            if (el.childElementCount === 0 || el.offsetHeight === 0) continue;
            extra += el.offsetHeight + gap;
        }
        return extra;
    });
}

/**
 * What is wrong with seeing and tapping `locator` where it is now: it must be wholly inside the viewport, and a tap at
 * its centre and at the middle of each edge (2 px in) must hit it.
 */
async function coverProblems(locator: Locator, what: string): Promise<string[]> {
    await expect(locator, what).toBeVisible();
    return locator.evaluate((el, what) => {
        const r = el.getBoundingClientRect();
        const at = `${Math.round(r.left)},${Math.round(r.top)} ${Math.round(r.width)}x${Math.round(r.height)}`;
        if (r.width === 0 || r.height === 0) return [`${what} has no size`];
        if (r.left < -0.5 || r.top < -0.5 || r.right > window.innerWidth + 0.5 || r.bottom > window.innerHeight + 0.5) {
            return [`${what} ${at} is outside the viewport ${window.innerWidth}x${window.innerHeight}`];
        }
        const [cx, cy] = [r.left + r.width / 2, r.top + r.height / 2];
        for (const [x, y] of [[cx, cy], [cx, r.top + 2], [cx, r.bottom - 2], [r.left + 2, cy], [r.right - 2, cy]]) {
            const hit = document.elementFromPoint(x, y);
            if (!hit || !el.contains(hit)) {
                const by = hit ? `${hit.tagName.toLowerCase()}.${hit.getAttribute('class') ?? ''} "${(hit.textContent ?? '').trim().slice(0, 30)}"` : 'nothing';
                return [`${what} ${at} is covered at ${Math.round(x)},${Math.round(y)} by ${by}`];
            }
        }
        return [];
    }, what);
}

/** Scrolls `locator` into view when it is not wholly in view, then what is wrong with seeing and tapping it. */
async function reachProblems(page: Page, locator: Locator, what: string): Promise<string[]> {
    await expect(locator, what).toBeVisible();
    await locator.scrollIntoViewIfNeeded();
    await settle(page);
    return coverProblems(locator, what);
}

/**
 * Scrolls the stage's scroller from its top to its end in 40 px steps. At each step every row of `rows` that is wholly
 * inside the scroller must be what a tap hits at its centre and at two corners (2 px in, further on a rounded corner,
 * whose outside is not the row), and must meet neither the HUD, the dock, the finished banner, the versus notice nor a
 * tried chip. Every row must be wholly inside at one step at least. Returns the failures, one a row; the scroller is
 * left where it was.
 */
async function coveredRows(page: Page, rows: Locator[]): Promise<string[]> {
    expect(rows.length, 'rows to check').toBeGreaterThan(0);
    const handles = [];
    for (const row of rows) handles.push((await row.elementHandle())!);
    return (await stageScroll(page)).evaluate((scroller, rows) => {
        const name = (el: Element) => `${el.getAttribute('class')?.split(' ')[0] ?? el.tagName.toLowerCase()} "${(el.getAttribute('aria-label') ?? el.textContent ?? '').trim().slice(0, 30)}"`;
        const seen = rows.map(() => false);
        const failed = new Map<number, string>();
        const was = scroller.scrollTop;
        const max = Math.max(0, scroller.scrollHeight - scroller.clientHeight);
        const stops: number[] = [];
        for (let y = 0; y < max; y += 40) stops.push(y);
        stops.push(max);
        for (const stop of stops) {
            scroller.scrollTop = stop;
            const frame = scroller.getBoundingClientRect();
            const left = frame.left + scroller.clientLeft;
            const top = frame.top + scroller.clientTop;
            const [right, bottom] = [left + scroller.clientWidth, top + scroller.clientHeight];
            const covers = [...document.querySelectorAll('header.hud, [data-testid="dock"], [data-testid="finished-banner"], [data-testid="versus-notice"], [data-testid="tried"]')];
            rows.forEach((row, i) => {
                const el = row as HTMLElement;
                const r = el.getBoundingClientRect();
                if (r.width === 0 || r.height === 0) return;
                if (r.top < top - 0.5 || r.bottom > bottom + 0.5 || r.left < left - 0.5 || r.right > right + 0.5) return;
                seen[i] = true;
                if (failed.has(i)) return;
                const style = getComputedStyle(el);
                const inset = (radius: string) => Math.max(2, Math.ceil(Math.min(parseFloat(radius) || 0, r.width / 2, r.height / 2) * 0.3) + 1);
                const [a, b] = [inset(style.borderTopLeftRadius), inset(style.borderBottomRightRadius)];
                for (const [x, y] of [[r.left + r.width / 2, r.top + r.height / 2], [r.left + a, r.top + a], [r.right - b, r.bottom - b]]) {
                    const hit = document.elementFromPoint(x, y);
                    if (!hit || !el.contains(hit)) {
                        failed.set(i, `${name(el)}: covered at scrollTop ${stop}, ${Math.round(x)},${Math.round(y)}, by ${hit ? name(hit) : 'nothing'}`);
                        return;
                    }
                }
                for (const cover of covers) {
                    const c = cover.getBoundingClientRect();
                    if (c.width === 0 || c.height === 0) continue;
                    if (c.left < r.right - 0.5 && r.left < c.right - 0.5 && c.top < r.bottom - 0.5 && r.top < c.bottom - 0.5) {
                        failed.set(i, `${name(el)}: ${name(cover)} lies over it at scrollTop ${stop}`);
                        return;
                    }
                }
            });
        }
        scroller.scrollTop = was;
        rows.forEach((row, i) => {
            if (!seen[i]) failed.set(i, `${name(row as Element)}: never wholly inside the scroller (scrolls ${max} px)`);
        });
        return [...failed.values()];
    }, handles);
}

/** Every part of whichever board is on screen. */
function boardRows(page: Page): Promise<Locator[]> {
    return page
        .getByTestId('board')
        .locator('.kit-tile, .lw-top, .lw-slot-empty, .cn-title, .qf-dots, .qf-card, .qf-over, .steps-head, .steps-card, .steps-answer')
        .all();
}

/**
 * The rounds in play order, each with what shows once it is open and, for Longest Word and Associations, the move
 * that brings up the rest of the board (the rack and the word input after Stop; a column's guess input).
 */
const PLAY_ROUNDS: { name: string; opened: (page: Page) => Promise<void>; play?: { what: string; run: (page: Page) => Promise<void> } }[] = [
    {
        name: 'Longest Word',
        opened: (page) => expect(page.getByRole('button', { name: 'Stop' })).toBeVisible(),
        play: {
            what: 'after Stop',
            run: async (page) => {
                await boardLetters(page);
                await expect(page.getByTestId('dock').getByLabel('Your word')).toBeVisible();
            },
        },
    },
    { name: 'Connections', opened: (page) => expect(page.getByTestId('connections-title')).toBeVisible() },
    { name: 'Quickfire', opened: (page) => expect(page.getByTestId('question-number')).toHaveText('Question 1 of 10') },
    { name: 'Step by Step', opened: (page) => expect(page.getByTestId('dock').getByLabel('Your guess')).toBeVisible() },
    {
        name: 'Associations',
        opened: (page) => expect(page.getByRole('button', { name: 'Open field A1' })).toBeVisible(),
        play: {
            what: 'column A input open',
            run: async (page) => {
                await page.getByRole('button', { name: 'Guess column A', exact: true }).click();
                await expect(page.getByTestId('dock').getByLabel('Column A', { exact: true })).toBeVisible();
            },
        },
    },
];

/**
 * A new player's match, walked through every round: `check` runs on each round as it opens and again after the
 * round's play move (Longest Word after Stop, Associations with a column input open), with where it is.
 */
async function everyRound(page: Page, check: (where: string) => Promise<void>): Promise<void> {
    await register(page);
    await kickOff(page);
    for (const round of PLAY_ROUNDS) {
        if (round.name !== 'Longest Word') await tab(page, round.name);
        await round.opened(page);
        await settle(page);
        await check(round.name);
        if (round.play) {
            await round.play.run(page);
            await settle(page);
            await check(`${round.name} (${round.play.what})`);
        }
    }
}

/** What leaves the viewport: the edges of `b` outside 0..w x 0..h (half a pixel of rounding allowed). */
function outside(b: Box, w: number, h: number): string[] {
    const edges: string[] = [];
    if (b.x < -0.5) edges.push(`left ${Math.round(b.x)}`);
    if (b.y < -0.5) edges.push(`top ${Math.round(b.y)}`);
    if (b.x + b.width > w + 0.5) edges.push(`right ${Math.round(b.x + b.width)} > ${w}`);
    if (b.y + b.height > h + 0.5) edges.push(`bottom ${Math.round(b.y + b.height)} > ${h}`);
    return edges;
}

/**
 * Lead decision 23 above 640 px of height, for the board on screen now: with the scroller at its top the board box is
 * inside the viewport, wholly inside the scroller and above the dock, the scroller scrolls by no more than the dock's
 * tried chip row and open input sheet take (#73: those never resize the board; with one of them there, every part of
 * the board is walked with coveredRows), and neither the finished banner nor a tried chip lies over the board.
 */
async function fitProblems(page: Page, v: { width: number; height: number }, where: string): Promise<string[]> {
    const problems: string[] = [];
    const was = await scrollStage(page, 0);
    const board = await boxOf(page.getByTestId('board'), `${where}: board`);
    const stage = await boxOf(await stageScroll(page), `${where}: scroller`);
    const dock = await boxOf(page.getByTestId('dock'), `${where}: dock`);
    const edges = outside(board, v.width, v.height);
    if (edges.length) problems.push(`${where}: board ${describeBox(board)} (${edges.join(', ')})`);
    const cut = outside({ ...board, x: board.x - stage.x, y: board.y - stage.y }, stage.width, stage.height);
    if (cut.length) problems.push(`${where}: board ${describeBox(board)} cut off by the scroller ${describeBox(stage)} (${cut.join(', ')})`);
    if (board.y + board.height > dock.y + 0.5) problems.push(`${where}: board ${describeBox(board)} runs under the dock ${describeBox(dock)}`);
    const extra = await dockExtra(page);
    const inner = await (await stageScroll(page)).evaluate((el) => ({ scroll: el.scrollHeight, client: el.clientHeight }));
    if (inner.scroll > inner.client + extra + 1) {
        problems.push(`${where}: the stage scrolls (scrollHeight ${inner.scroll} > clientHeight ${inner.client} + ${extra} of chips and sheet)`);
    }
    if (extra > 0) problems.push(...(await coveredRows(page, await boardRows(page))).map((p) => `${where}: ${p}`));
    // What takes no stage height (the finished banner, the dock's tried chips) covers no part of the board.
    for (const cover of await page.getByTestId('finished-banner').or(page.getByTestId('tried')).all()) {
        const c = await cover.boundingBox();
        if (!c || !c.width) continue;
        // Half a pixel of rounding allowed.
        const overlaps = c.x < board.x + board.width - 0.5 && board.x < c.x + c.width - 0.5 && c.y < board.y + board.height - 0.5 && board.y < c.y + c.height - 0.5;
        if (overlaps) problems.push(`${where}: "${await cover.textContent()}" ${describeBox(c)} covers the board ${describeBox(board)}`);
    }
    await scrollStage(page, was);
    return problems;
}

/** A wrong guess in the round on screen: Step by Step's guess input, or Associations' column B sheet. */
async function wrongGuess(page: Page, round: 'Step by Step' | 'Associations'): Promise<void> {
    const dock = page.getByTestId('dock');
    if (round === 'Step by Step') {
        await dock.getByLabel('Your guess').fill('Nobody At All');
    } else {
        await page.getByRole('button', { name: 'Guess column B', exact: true }).click();
        await dock.getByLabel('Column B', { exact: true }).fill('Nobody At All');
    }
    await dock.getByRole('button', { name: 'Guess', exact: true }).click();
    await expect(page.getByTestId('tried')).toHaveText([round === 'Associations' ? 'B: Nobody At All' : 'Nobody At All']);
}

test.describe('stage 4', () => {
    // The issue's four sizes plus the landscape phone of the stage 3 HUD fold.
    for (const v of [...VIEWPORTS, { width: 844, height: 390 }]) {
        // Lead decision 23 (board fit): above 640 px of height every board fits the stage, not cut off and with no
        // scroll inside it (rows of at least 44 px where 48 do not fit). At 640 px of height and less the stage's
        // scroller scrolls (the dock follows the board, #73), so there the board only has to be reachable.
        const folded = v.height <= 640;
        test.describe(size(v), () => {
            test.use(viewport(v));

            test('every round: the board box is inside the viewport', async ({ page }) => {
                const problems: string[] = [];
                await everyRound(page, async (where) => {
                    if (!folded) {
                        problems.push(...(await fitProblems(page, v, where)));
                        return;
                    }
                    await scrollStage(page, 0);
                    const board = await boxOf(page.getByTestId('board'), `${where}: board`);
                    const stage = await boxOf(page.getByTestId('stage'), `${where}: stage`);
                    // Folded: the board is as wide as the viewport at most, the dock follows the stage, the scroller
                    // scrolled to its end shows the lowest part of the board (its last row) above the dock and the
                    // whole dock, every part of the board is uncovered on the way, and the document does not scroll.
                    if (board.x < -0.5 || board.x + board.width > v.width + 0.5) problems.push(`${where}: board ${describeBox(board)} wider than ${v.width}`);
                    const dock = await boxOf(page.getByTestId('dock'), `${where}: dock`);
                    if (dock.x < -0.5 || dock.x + dock.width > v.width + 0.5) problems.push(`${where}: dock ${describeBox(dock)} wider than ${v.width}`);
                    if (stage.y + stage.height > dock.y + 0.5) problems.push(`${where}: stage ${describeBox(stage)} runs under the dock ${describeBox(dock)}`);
                    const end = await (await stageScroll(page)).evaluate((el) => {
                        el.scrollTop = el.scrollHeight;
                        const boardEl = el.querySelector('[data-testid="board"]')!;
                        let bottom = boardEl.getBoundingClientRect().bottom;
                        for (const child of boardEl.querySelectorAll('*')) {
                            const box = child.getBoundingClientRect();
                            if (box.width > 0 && box.height > 0) bottom = Math.max(bottom, box.bottom);
                        }
                        const frame = el.getBoundingClientRect();
                        const dockBox = el.querySelector('[data-testid="dock"]')!.getBoundingClientRect();
                        const result = {
                            bottom,
                            stageTop: frame.top,
                            stageBottom: frame.bottom,
                            dock: { x: dockBox.x, y: dockBox.y, width: dockBox.width, height: dockBox.height },
                            scrolled: el.scrollTop,
                        };
                        el.scrollTop = 0;
                        return result;
                    });
                    const at = `${where}: scrolled ${Math.round(end.scrolled)} px, the board ends at ${Math.round(end.bottom)}`;
                    if (end.bottom > end.stageBottom + 0.5) problems.push(`${at}, below the scroller (${Math.round(end.stageBottom)})`);
                    if (end.bottom <= end.stageTop) problems.push(`${at}, above the scroller (${Math.round(end.stageTop)})`);
                    if (end.bottom > end.dock.y + 0.5) problems.push(`${at}, under the dock (${Math.round(end.dock.y)})`);
                    const dockEdges = outside(end.dock, v.width, v.height);
                    if (dockEdges.length) problems.push(`${where}: scrolled to the end, dock ${describeBox(end.dock)} (${dockEdges.join(', ')})`);
                    problems.push(...(await coveredRows(page, await boardRows(page))).map((p) => `${where}: ${p}`));
                    const doc = await page.evaluate(() => {
                        window.scrollTo(0, 200);
                        return { scroll: document.documentElement.scrollHeight, inner: window.innerHeight, y: window.scrollY };
                    });
                    if (doc.scroll > doc.inner) problems.push(`${where}: document scrollHeight ${doc.scroll} > ${doc.inner}`);
                    if (doc.y !== 0) problems.push(`${where}: the document scrolled to ${doc.y}`);
                });
                expect(problems, folded ? `boards not reachable at ${size(v)}` : `board boxes outside ${size(v)}`).toEqual([]);
            });

            test('every round: the dock is visible', async ({ page }) => {
                const problems: string[] = [];
                await everyRound(page, async (where) => {
                    const dock = page.getByTestId('dock');
                    await expect(dock, `${where}: dock`).toBeVisible();
                    // Above 640 px the dock is on screen as the round stands. On a folded screen, and with an input
                    // sheet open (it opens in the dock's flow, #73), it is on screen with the scroller at its end; an
                    // open sheet's input is on screen as soon as it opens.
                    const sheet = dock.locator('.kit-answer--sheet input');
                    const open = (await sheet.count()) > 0;
                    if (open && !folded) problems.push(...(await coverProblems(sheet, `${where}: the open input`)));
                    const was = folded || open ? await scrollStage(page, 'end') : null;
                    const box = await boxOf(dock, `${where}: dock`);
                    const edges = outside(box, v.width, v.height);
                    if (edges.length) problems.push(`${where}: dock ${describeBox(box)} (${edges.join(', ')})`);
                    if (was !== null) await scrollStage(page, was);
                });
                expect(problems, `docks not wholly on screen at ${size(v)}`).toEqual([]);
            });

            test('every round: no horizontal overflow (scrollWidth <= innerWidth)', async ({ page }) => {
                const problems: string[] = [];
                await everyRound(page, async (where) => {
                    const widths = await page.evaluate(() => ({ scroll: document.documentElement.scrollWidth, inner: window.innerWidth }));
                    if (widths.scroll > widths.inner) problems.push(`${where}: scrollWidth ${widths.scroll} > ${widths.inner}`);
                });
                expect(problems, `horizontal overflow at ${size(v)}`).toEqual([]);
            });

            test('every round: every visible button, link, input and tab is at least 44x44', async ({ page }) => {
                const problems: string[] = [];
                await everyRound(page, async (where) => {
                    for (const target of await smallTargets(page)) problems.push(`${where}: ${target}`);
                });
                expect(problems, `targets under 44x44 at ${size(v)}`).toEqual([]);
            });
        });
    }

    // Lead decision 23 for the states the walk through every round does not reach: a tried guess in the dock's chip
    // row (below 1024 px) or the side panel, Step by Step's guess input on step 2 next to it, Associations' column sheet
    // with it, and a finished game (the banner on every round). Every board still fits its stage.
    for (const v of [
        { width: 390, height: 844 },
        { width: 768, height: 1024 },
        { width: 1280, height: 800 },
    ]) {
        test.describe(`${size(v)} board fit`, () => {
            test.use(viewport(v));

            test('Step by Step: a wrong guess, then step 2 with the guess input', async ({ page }) => {
                const problems: string[] = [];
                const dock = page.getByTestId('dock');
                await register(page);
                await kickOff(page);
                await tab(page, 'Step by Step');
                await wrongGuess(page, 'Step by Step');
                await settle(page);
                problems.push(...(await fitProblems(page, v, 'Step by Step (a wrong guess)')));

                await dock.getByRole('button', { name: 'Next step' }).click();
                await expect(dock.getByLabel('Your guess')).toBeVisible();
                await expect(page.getByTestId('step-card').nth(1)).toHaveAttribute('data-state', 'current');
                await settle(page);
                problems.push(...(await fitProblems(page, v, 'Step by Step (step 2, the guess input)')));
                expect(problems, `boards that do not fit at ${size(v)}`).toEqual([]);
            });

            test('Associations: the column sheet, a wrong guess, then the column sheet with the tried guess', async ({ page }) => {
                const problems: string[] = [];
                const dock = page.getByTestId('dock');
                await register(page);
                await kickOff(page);
                await tab(page, 'Associations');
                await page.getByRole('button', { name: 'Guess column A', exact: true }).click();
                await expect(dock.getByLabel('Column A', { exact: true })).toBeVisible();
                await settle(page);
                problems.push(...(await fitProblems(page, v, 'Associations (column sheet)')));

                await wrongGuess(page, 'Associations');
                await settle(page);
                problems.push(...(await fitProblems(page, v, 'Associations (a wrong guess)')));

                await page.getByRole('button', { name: 'Guess column C', exact: true }).click();
                await expect(dock.getByLabel('Column C', { exact: true })).toBeVisible();
                await settle(page);
                problems.push(...(await fitProblems(page, v, 'Associations (column sheet, a tried guess)')));
                expect(problems, `boards that do not fit at ${size(v)}`).toEqual([]);
            });

            test('a finished game: every round with the banner (and the tried guesses)', async ({ page }) => {
                const problems: string[] = [];
                await register(page);
                await kickOff(page);
                await tab(page, 'Step by Step');
                await wrongGuess(page, 'Step by Step');
                await tab(page, 'Associations');
                await wrongGuess(page, 'Associations');
                await page.getByRole('tab', { name: 'Full Time', exact: true }).click();
                await page.getByRole('button', { name: 'Finish game' }).click();
                await expect(page.getByTestId('final-score')).toBeVisible();

                for (const round of ['Longest Word', 'Connections', 'Quickfire', 'Step by Step', 'Associations']) {
                    await tab(page, round);
                    await expect(page.getByTestId('finished-banner'), `${round}: banner`).toHaveText('This game is finished. Use New game to play again.');
                    await expect(status(page), `${round}: status`).toBeVisible();
                    await settle(page);
                    problems.push(...(await fitProblems(page, v, `${round} (finished)`)));
                }
                expect(problems, `boards that do not fit at ${size(v)}`).toEqual([]);
            });
        });
    }

    test.describe('390x844', () => {
        test.use(viewport({ width: 390, height: 844 }));

        test('during play the document does not scroll (scrollHeight <= innerHeight)', async ({ page }) => {
            const problems: string[] = [];
            await everyRound(page, async (where) => {
                const doc = await page.evaluate(() => {
                    window.scrollTo(0, 200);
                    return { scroll: document.documentElement.scrollHeight, inner: window.innerHeight, y: window.scrollY };
                });
                if (doc.scroll > doc.inner) problems.push(`${where}: scrollHeight ${doc.scroll} > ${doc.inner}`);
                if (doc.y !== 0) problems.push(`${where}: the document scrolled to ${doc.y}`);
            });
            expect(problems, 'document scroll during play').toEqual([]);
        });

        test('focusing the dock input leaves the board box unchanged', async ({ page }) => {
            const board = page.getByTestId('board');
            const dock = page.getByTestId('dock');
            const changes: string[] = [];
            const compare = (where: string, before: Box, after: Box) => {
                if (describeBox(before) !== describeBox(after)) changes.push(`${where}: board ${describeBox(before)} became ${describeBox(after)}`);
            };

            await register(page);
            await kickOff(page);

            // Longest Word: the word input after Stop.
            await boardLetters(page);
            await settle(page);
            let before = await boxOf(board, 'board');
            await dock.getByLabel('Your word').focus();
            await expect(dock.getByLabel('Your word')).toBeFocused();
            await settle(page);
            compare('Longest Word', before, await boxOf(board, 'board'));

            // Step by Step: the guess input.
            await tab(page, 'Step by Step');
            await expect(dock.getByLabel('Your guess')).toBeVisible();
            await settle(page);
            before = await boxOf(board, 'board');
            await dock.getByLabel('Your guess').focus();
            await expect(dock.getByLabel('Your guess')).toBeFocused();
            await settle(page);
            compare('Step by Step', before, await boxOf(board, 'board'));

            // Associations: the column input opens in the dock and takes the focus. The board keeps its size and its
            // place in the scroller (the scroller moves to show the input, #73).
            await tab(page, 'Associations');
            await expect(page.getByRole('button', { name: 'Open field A1' })).toBeVisible();
            await settle(page);
            before = await boxInScroll(page, board, 'board');
            await page.getByRole('button', { name: 'Guess column A', exact: true }).click();
            const column = dock.getByLabel('Column A', { exact: true });
            await expect(column).toBeVisible();
            await column.focus();
            await expect(column).toBeFocused();
            await settle(page);
            compare('Associations', before, await boxInScroll(page, board, 'board'));
            expect(await coverProblems(column, 'the column input'), 'the column input is in view').toEqual([]);

            expect(changes, 'board boxes changed by the dock input').toEqual([]);
        });
    });

    test.describe('1280x800', () => {
        test.use(viewport({ width: 1280, height: 800 }));

        test('the side panel shows the tried guesses', async ({ page }) => {
            const side = page.getByTestId('side-panel');
            const dock = page.getByTestId('dock');
            const stage = page.getByTestId('stage');
            await register(page);
            await kickOff(page);

            // Step by Step: a wrong guess is a chip in the side panel, nowhere else.
            await tab(page, 'Step by Step');
            await dock.getByLabel('Your guess').fill('Nobody At All');
            await dock.getByRole('button', { name: 'Guess', exact: true }).click();
            await expect(side.getByTestId('tried')).toHaveText(['Nobody At All']);
            await expect(side.getByTestId('tried')).toBeVisible();
            await expect(page.getByTestId('tried')).toHaveCount(1);
            await expect(dock.getByTestId('tried')).toHaveCount(0);
            await expect(stage.getByTestId('tried')).toHaveCount(0);

            // Associations: the same for a wrong column guess.
            await tab(page, 'Associations');
            await page.getByRole('button', { name: 'Guess column B', exact: true }).click();
            await dock.getByLabel('Column B', { exact: true }).fill('Nobody At All');
            await dock.getByRole('button', { name: 'Guess', exact: true }).click();
            await expect(side.getByTestId('tried')).toHaveText(['B: Nobody At All']);
            await expect(side.getByTestId('tried')).toBeVisible();
            await expect(page.getByTestId('tried')).toHaveCount(1);
            await expect(dock.getByTestId('tried')).toHaveCount(0);
            await expect(stage.getByTestId('tried')).toHaveCount(0);
        });
    });

    // The round list from 1024 px, at its widest: every round done at its maximum (the three-digit Quickfire pip), on
    // the stubbed API. No name is cut off: the name element is as wide as its text and ends inside its tab.
    for (const v of [
        { width: 1024, height: 768 },
        { width: 1280, height: 800 },
    ]) {
        test.describe(size(v), () => {
            test.use(viewport(v));

            test('the round list shows every round name in full', async ({ page }) => {
                await openMatchWith(page, gameWithRoundsDone({ longest_word: 24, connections: 16, quickfire: 100, steps: 20, associations: 30 }));
                const list = page.getByTestId('round-list');
                await expect(list.getByRole('tab')).toHaveCount(6);
                const problems: string[] = [];
                for (const title of ['Longest Word', 'Connections', 'Quickfire', 'Step by Step', 'Associations', 'Full Time']) {
                    const name = list.getByRole('tab', { name: title, exact: true }).getByTestId('round-name');
                    await expect(name, `${title}: name`).toBeVisible();
                    await expect(name, `${title}: name text`).toHaveText(title);
                    const fit = await name.evaluate((el) => ({
                        scroll: el.scrollWidth,
                        client: el.clientWidth,
                        right: el.getBoundingClientRect().right,
                        tabRight: el.closest('[role="tab"]')!.getBoundingClientRect().right,
                    }));
                    if (fit.scroll > fit.client) problems.push(`${title}: scrollWidth ${fit.scroll} > clientWidth ${fit.client}`);
                    if (fit.right > fit.tabRight + 0.5) problems.push(`${title}: the name ends at ${Math.round(fit.right)}, past its tab (${Math.round(fit.tabRight)})`);
                }
                expect(problems, `round names cut off at ${size(v)}`).toEqual([]);
            });
        });
    }

    // At the issue's phone and desktop sizes. The observer starts once the Quickfire board is visible.
    test.describe('layout shift', () => {
        for (const v of [
            { width: 390, height: 844 },
            { width: 1280, height: 800 },
        ]) {
            test.describe(size(v), () => {
                test.use(viewport(v));

                test('no layout shift without recent input during a scripted Quickfire round and Associations opens', async ({ page }) => {
                    await register(page);
                    await kickOff(page);
                    await tab(page, 'Quickfire');
                    await expect(page.getByTestId('board')).toBeVisible();
                    await watchLayoutShifts(page);

                    await scriptedRound(page, async () => {});

                    const shifts = await layoutShifts(page);
                    const unprompted = shifts.filter((s) => !s.hadRecentInput);
                    const total = unprompted.reduce((sum, s) => sum + s.value, 0);
                    expect(
                        total,
                        `layout shift without recent input: ${unprompted.map((s) => `${s.value.toFixed(4)} at ${Math.round(s.at)} ms [${s.sources.join(', ')}]`).join('; ')}`,
                    ).toBe(0);
                });

                test('board and dock boxes stay equal across those actions', async ({ page }) => {
                    const board = page.getByTestId('board');
                    const dock = page.getByTestId('dock');
                    await register(page);
                    await kickOff(page);
                    await tab(page, 'Quickfire');
                    await expect(board).toBeVisible();
                    await settle(page);
                    // Both boxes as they lie in the scroller, wherever it is scrolled to (#73).
                    const boxes = async () => ({
                        board: describeBox(await boxInScroll(page, board, 'board')),
                        dock: describeBox(await boxInScroll(page, dock, 'dock')),
                    });
                    const first = await boxes();

                    const changes: string[] = [];
                    await scriptedRound(page, async (where) => {
                        await settle(page);
                        const now = await boxes();
                        if (now.board !== first.board) changes.push(`${where}: board ${first.board} became ${now.board}`);
                        if (now.dock !== first.dock) changes.push(`${where}: dock ${first.dock} became ${now.dock}`);
                    });
                    expect(changes, 'board and dock boxes across the scripted round').toEqual([]);
                });
            });
        }
    });
});

// The dock follows the board (#73). The match's third grid row is gone: under the HUD one scroller holds the board and
// then the dock in normal flow, so nothing lies over the board. Phone viewports, on the real API unless stubbed.

const DOCK_PHONES = [
    { width: 390, height: 844 },
    { width: 360, height: 640 },
];

const ROUND_TITLES = ['Longest Word', 'Connections', 'Quickfire', 'Step by Step', 'Associations'] as const;

/** The `count` parts of the board on screen that `selector` finds. */
async function boardParts(page: Page, selector: string, count: number, where: string): Promise<Locator[]> {
    const found = page.getByTestId('board').locator(selector);
    await expect(found, `${where}: parts of the board`).toHaveCount(count);
    return found.all();
}

/** The parts of every board, during the round and once it is over. */
const PARTS = {
    longestWordPlay: ['.lw-top, [data-testid="word-slots"] .lw-cell, [data-testid="rack-tile"]', 25],
    longestWordDone: ['.lw-word, [data-testid="rack-tile"]', 14],
    connections: ['.cn-title, .cn-item', 17],
    quickfirePlay: ['.qf-dots, [data-testid="question"], [data-testid="options"] button', 6],
    quickfireDone: ['.qf-dots, .qf-over', 2],
    stepsPlay: ['.steps-head, [data-testid="step-card"], .steps-answer', 9],
    stepsDone: ['[data-testid="step-card"], .steps-answer', 8],
    associations: ['.assoc-tile', 21],
} as const;

/** The parts of the board on screen that cannot be scrolled to, or that something lies over on the way. */
async function unreachable(page: Page, [selector, count]: readonly [string, number], where: string): Promise<string[]> {
    await settle(page);
    return (await coveredRows(page, await boardParts(page, selector, count, where))).map((p) => `${where}: ${p}`);
}

/** A new player's match, finished with every round open, walked through every round. */
async function everyFinishedRound(page: Page, check: (where: string) => Promise<void>): Promise<void> {
    await register(page);
    await kickOff(page);
    await page.getByRole('tab', { name: 'Full Time', exact: true }).click();
    await page.getByRole('button', { name: 'Finish game' }).click();
    await expect(page.getByTestId('final-score')).toBeVisible();
    for (const round of ROUND_TITLES) {
        await tab(page, round);
        await expect(page.getByTestId('finished-banner'), `${round}: banner`).toBeVisible();
        await expect(status(page), `${round}: status`).toBeVisible();
        await settle(page);
        await check(`${round} (finished game)`);
    }
}

/** The board's top with the scroller at its top: neither the HUD nor the dock overlaps the board, and a tap just under its top edge hits it. */
async function boardTopProblems(page: Page, where: string): Promise<string[]> {
    const was = await scrollStage(page, 0);
    const found = await page.evaluate(() => {
        const board = document.querySelector('[data-testid="board"]')!;
        const mine = board.getBoundingClientRect();
        const problems: string[] = [];
        for (const [name, selector] of [['the HUD', 'header.hud'], ['the dock', '[data-testid="dock"]']]) {
            const box = document.querySelector(selector)!.getBoundingClientRect();
            if (box.height === 0) continue;
            if (box.left < mine.right - 0.5 && mine.left < box.right - 0.5 && box.top < mine.bottom - 0.5 && mine.top < box.bottom - 0.5) {
                problems.push(`${name} (${Math.round(box.top)} to ${Math.round(box.bottom)}) overlaps the board (${Math.round(mine.top)} to ${Math.round(mine.bottom)})`);
            }
        }
        for (const share of [0.25, 0.5, 0.75]) {
            const hit = document.elementFromPoint(mine.left + mine.width * share, mine.top + 2);
            if (!hit || !board.contains(hit)) problems.push(`the board's top is covered by ${hit ? `${hit.tagName.toLowerCase()}.${hit.getAttribute('class') ?? ''}` : 'nothing'}`);
        }
        return problems;
    });
    await scrollStage(page, was);
    return found.map((p) => `${where}: ${p}`);
}

/** A match whose Connections round has ten pairs, as one from before #86 has, none of them linked (stubbed). */
function gameWithTenPairs(): unknown {
    const game = fixture<{ max: number; rounds: { connections: { max: number; view: { left: { id: number; text: string; result: string | null }[]; right: { id: string; text: string; linked: number | null }[]; remaining: number } } } }>(
        'current-game.json',
    );
    const round = game.rounds.connections;
    while (round.view.left.length < 10) {
        const n = round.view.left.length;
        round.view.left.push({ id: n, text: `Left item ${n + 1}`, result: null });
        round.view.right.push({ id: `extra-${n}`, text: `Right item ${n + 1}`, linked: null });
    }
    round.view.remaining = 10;
    game.max += 20 - round.max;
    round.max = 20;
    return game;
}

/** The ten-pair round on screen: during play (`gameWithTenPairs`) or finished (the fixture of a game from before #86). */
async function openTenPairs(page: Page, game: unknown): Promise<void> {
    await openMatchWith(page, game);
    await tab(page, 'Connections');
    await expect(page.getByTestId('connections-left').locator('.cn-item')).toHaveCount(10);
    await page.evaluate(() => document.fonts.ready.then(() => undefined));
    await settle(page);
}

/** The document and `.match` stand where they were: only the stage's scroller scrolls. */
async function pageStands(page: Page, where: string): Promise<void> {
    const found = await page.evaluate(() => ({
        y: window.scrollY,
        match: document.querySelector('[data-testid="match"]')!.scrollTop,
        scroll: document.documentElement.scrollHeight,
        inner: window.innerHeight,
    }));
    expect(found.y, `${where}: document scroll position`).toBe(0);
    expect(found.match, `${where}: .match scroll position`).toBe(0);
    expect(found.scroll, `${where}: document scrollHeight`).toBeLessThanOrEqual(found.inner);
}

test.describe('the dock follows the board (#73)', () => {
    for (const v of DOCK_PHONES) {
        test.describe(size(v), () => {
            test.use(viewport(v));

            test('every board part is reachable and uncovered: each round during play, once finished and on the finished game', async ({ page }) => {
                const problems: string[] = [];
                const check = async (parts: readonly [string, number], where: string) => problems.push(...(await unreachable(page, parts, where)));
                const dock = page.getByTestId('dock');
                await register(page);
                await kickOff(page);

                const letters = await boardLetters(page);
                await check(PARTS.longestWordPlay, 'Longest Word');
                const word = bestWord(letters);
                await dock.getByLabel('Your word').fill(word);
                await dock.getByRole('button', { name: 'Lock in' }).click();
                await expect(status(page)).toHaveText(`+${word.length * 2} points`);
                await check(PARTS.longestWordDone, 'Longest Word (round over)');

                await tab(page, 'Connections');
                await expect(page.getByTestId('connections-title')).toBeVisible();
                await check(PARTS.connections, 'Connections');
                await playConnections(page);
                await check(PARTS.connections, 'Connections (round over)');

                await tab(page, 'Quickfire');
                await expect(page.getByTestId('question-number')).toHaveText('Question 1 of 10');
                await check(PARTS.quickfirePlay, 'Quickfire');
                await playQuickfire(page, (q) => q.answer);
                await expect(page.getByTestId('question')).toHaveCount(0, { timeout: 15_000 });
                await check(PARTS.quickfireDone, 'Quickfire (round over)');

                await tab(page, 'Step by Step');
                await expect(dock.getByLabel('Your guess')).toBeVisible();
                const steps = await stepPuzzle(page);
                for (let step = 2; step <= 7; step++) {
                    await dock.getByRole('button', { name: 'Next step' }).click();
                    await expect(page.getByTestId('step-card').nth(step - 1)).toHaveAttribute('data-state', 'current');
                }
                await check(PARTS.stepsPlay, 'Step by Step (step 7)');
                await dock.getByLabel('Your guess').fill(stepGuess(steps));
                await dock.getByRole('button', { name: 'Guess', exact: true }).click();
                await expect(page.getByTestId('steps-answer')).toHaveText(steps.answer);
                await check(PARTS.stepsDone, 'Step by Step (round over)');

                await tab(page, 'Associations');
                await expect(page.getByRole('button', { name: 'Open field A1' })).toBeVisible();
                await check(PARTS.associations, 'Associations');
                const puzzle = await associationsPuzzle(page);
                await page.getByRole('button', { name: 'Guess column A', exact: true }).click();
                await expect(dock.getByLabel('Column A', { exact: true })).toBeVisible();
                await check(PARTS.associations, 'Associations (column A input open)');
                await dock.getByLabel('Column A', { exact: true }).fill(puzzle.columns[0].typed);
                await dock.getByRole('button', { name: 'Guess', exact: true }).click();
                await expect(page.getByText(`Right, it’s ${puzzle.columns[0].answer}! +5.`)).toBeVisible();
                await guessAssociation(page, 'F', puzzle.final);
                await expect(status(page)).toHaveText('Solved, 30 points');
                await check(PARTS.associations, 'Associations (round over)');

                // Every round is over, so the game is finished: the banner is there too.
                const done = [PARTS.longestWordDone, PARTS.connections, PARTS.quickfireDone, PARTS.stepsDone, PARTS.associations];
                for (const [i, round] of ROUND_TITLES.entries()) {
                    await tab(page, round);
                    await expect(page.getByTestId('finished-banner'), `${round}: banner`).toBeVisible();
                    await check(done[i], `${round} (finished game)`);
                }
                await pageStands(page, 'after every round');
                expect(problems, `board parts not reachable or covered at ${size(v)}`).toEqual([]);
            });

            test('a ten-pair Connections round from before #86: all ten rows a side, during play and finished', async ({ page }) => {
                const parts = ['.cn-title, .cn-item', 21] as const;
                await openTenPairs(page, gameWithTenPairs());
                const problems = await unreachable(page, parts, 'ten pairs');
                await openTenPairs(page, fixture('finished-game-legacy-connections.json'));
                await expect(page.getByTestId('finished-banner')).toBeVisible();
                problems.push(...(await unreachable(page, parts, 'ten pairs (finished)')));
                await scrollStage(page, 'end');
                const dock = page.getByTestId('dock');
                problems.push(...(await coverProblems(dock.getByTestId('round-result'), 'ten pairs (finished): the result plate')));
                problems.push(...(await coverProblems(dock.getByRole('button', { name: /^(Next: |See your result)/ }), 'ten pairs (finished): Next')));
                await pageStands(page, 'ten pairs');
                expect(problems, `ten-pair rows not reachable or covered at ${size(v)}`).toEqual([]);
            });

            test('the dock is not fixed: on every round it follows the stage in the scroller', async ({ page }) => {
                const problems: string[] = [];
                await everyRound(page, async (where) => {
                    await expect((await stageScroll(page)).getByTestId('dock'), `${where}: the dock is in the scroller`).toHaveCount(1);
                    const style = await page.getByTestId('dock').evaluate((el) => ({ position: getComputedStyle(el).position, transform: getComputedStyle(el).transform }));
                    if (style.position === 'fixed' || style.position === 'sticky') problems.push(`${where}: the dock is position ${style.position}`);
                    if (style.transform !== 'none') problems.push(`${where}: the dock has transform ${style.transform}`);
                    const stage = await boxOf(page.getByTestId('stage'), `${where}: stage`);
                    const dock = await boxOf(page.getByTestId('dock'), `${where}: dock`);
                    if (dock.y < stage.y + stage.height - 0.5) problems.push(`${where}: the dock ${describeBox(dock)} starts above the end of the stage ${describeBox(stage)}`);
                    await pageStands(page, where);
                });
                expect(problems, `fixed docks at ${size(v)}`).toEqual([]);
            });

            test('the board top is not covered at scroll position 0, on every round', async ({ page }) => {
                const problems: string[] = [];
                await everyRound(page, async (where) => {
                    problems.push(...(await boardTopProblems(page, where)));
                });
                expect(problems, `covered board tops at ${size(v)}`).toEqual([]);
            });

            test('the board top is not covered on any round of a finished game (the banner)', async ({ page }) => {
                const problems: string[] = [];
                await everyFinishedRound(page, async (where) => {
                    problems.push(...(await boardTopProblems(page, where)));
                    problems.push(...(await coveredRows(page, await boardRows(page))).map((p) => `${where}: ${p}`));
                });
                expect(problems, `covered boards at ${size(v)}`).toEqual([]);
            });

            test('a finished Connections round: scrolling to the end shows the result plate and Next, which works', async ({ page }) => {
                await register(page);
                await kickOff(page);
                await tab(page, 'Connections');
                await playConnections(page);
                const dock = page.getByTestId('dock');
                const result = dock.getByTestId('round-result');
                const next = dock.getByRole('button', { name: 'Next: Quickfire' });
                await scrollStage(page, 0);
                await scrollStage(page, 'end');
                expect([...(await coverProblems(result, 'the result plate')), ...(await coverProblems(next, 'Next'))], 'with the scroller at its end').toEqual([]);
                await scrollStage(page, 0);
                expect(await reachProblems(page, next, 'Next'), 'Next scrolled into view').toEqual([]);
                await pageStands(page, 'Connections (round over)');
                await next.click();
                await expect(currentRound(page, 'Quickfire')).toBeVisible();
            });

            test('Step by Step: a wrong guess is a chip that can be reached, and the board keeps its place', async ({ page }) => {
                await register(page);
                await kickOff(page);
                await tab(page, 'Step by Step');
                await expect(page.getByTestId('dock').getByLabel('Your guess')).toBeVisible();
                await settle(page);
                // The guess input leaves the dock after a guess, so the board gets its room: its height is not compared.
                const before = await boxInScroll(page, page.getByTestId('board'), 'board');
                await wrongGuess(page, 'Step by Step');
                await settle(page);
                const after = await boxInScroll(page, page.getByTestId('board'), 'board');
                expect(describeBox({ ...after, height: 0 }), 'board left, top and width').toBe(describeBox({ ...before, height: 0 }));
                expect(await reachProblems(page, page.getByTestId('dock').getByTestId('tried'), 'the tried chip')).toEqual([]);
                await expect(page.getByTestId('dock').locator('#dock-tried')).toHaveCount(1);
                expect(await page.getByTestId('dock').evaluate((el) => el.querySelector('#dock-tried') === el.lastElementChild), 'the chips are the dock\'s last row').toBe(true);
                await pageStands(page, 'Step by Step');
            });

            test('Associations: a wrong guess is a chip that moves neither the board, the status line nor the action', async ({ page }) => {
                await register(page);
                await kickOff(page);
                await tab(page, 'Associations');
                await expect(page.getByRole('button', { name: 'Open field A1' })).toBeVisible();
                await settle(page);
                const dock = page.getByTestId('dock');
                const boxes = async () => ({
                    board: describeBox(await boxInScroll(page, page.getByTestId('board'), 'board')),
                    status: describeBox(await boxInScroll(page, dock.getByTestId('status-head'), 'status head')),
                    action: describeBox(await boxInScroll(page, dock.getByRole('button', { name: 'Give up and reveal the answers' }), 'action')),
                });
                const before = await boxes();
                await wrongGuess(page, 'Associations');
                await expect(dock.getByRole('textbox')).toHaveCount(0);
                await settle(page);
                expect(await boxes()).toEqual(before);
                expect(await reachProblems(page, dock.getByTestId('tried'), 'the tried chip')).toEqual([]);
                expect(await dock.evaluate((el) => el.querySelector('#dock-tried') === el.lastElementChild), 'the chips are the dock\'s last row').toBe(true);
                expect(await coveredRows(page, await boardRows(page)), 'the board with a tried chip').toEqual([]);
                await pageStands(page, 'Associations');
            });

            test('a tried chip next to the guess input takes nothing from the board (stubbed Step by Step)', async ({ page }) => {
                const at = (tried: string[]) => {
                    const game = fixture<{ rounds: { steps: { view: Record<string, unknown> } } }>('current-game.json');
                    Object.assign(game.rounds.steps.view, { step: 2, worth: 18, clues: ['Founded in 1900', 'Plays in red'], tried, guessed_this_step: false });
                    return game;
                };
                await stubApi(page, signedInStubs({ 'GET /api/games/current': { json: at([]) }, 'POST /api/games/42/steps/guess': { json: at(['Nobody At All']) } }));
                await page.goto('/play');
                await tab(page, 'Step by Step');
                const dock = page.getByTestId('dock');
                await expect(dock.getByLabel('Your guess')).toBeVisible();
                await page.evaluate(() => document.fonts.ready.then(() => undefined));
                await settle(page);
                const boxes = async () => {
                    const head = await boxInScroll(page, dock.getByTestId('status-head'), 'status head');
                    return {
                        board: describeBox(await boxInScroll(page, page.getByTestId('board'), 'board')),
                        // Its width gives way to the "Wrong" word beside it; its place and height do not.
                        status: describeBox({ ...head, width: 0 }),
                        action: describeBox(await boxInScroll(page, dock.getByRole('button', { name: 'Next step' }), 'action')),
                        input: describeBox(await boxInScroll(page, dock.getByLabel('Your guess'), 'input')),
                    };
                };
                const before = await boxes();
                await dock.getByLabel('Your guess').fill('Nobody At All');
                await dock.getByRole('button', { name: 'Guess', exact: true }).click();
                await expect(dock.getByTestId('tried')).toHaveText(['Nobody At All']);
                await settle(page);
                expect(await boxes()).toEqual(before);
                expect(await reachProblems(page, dock.getByTestId('tried'), 'the tried chip')).toEqual([]);
            });
        });
    }

    // The on-screen keyboard, simulated by a lower viewport: Playwright opens no keyboard.
    test.describe('390x844, then 390x544 as with the keyboard open', () => {
        test.use(viewport({ width: 390, height: 844 }));

        const KEYBOARD = { width: 390, height: 544 };

        /** Focuses `input`, lowers the viewport and checks that it, the status line and the buttons can be seen and tapped. */
        async function withKeyboard(page: Page, input: Locator, buttons: string[]): Promise<void> {
            const dock = page.getByTestId('dock');
            await input.focus();
            await expect(input).toBeFocused();
            await page.setViewportSize(KEYBOARD);
            // The focused input is scrolled into view by itself.
            await expect.poll(() => coverProblems(input, 'the focused input'), { message: 'the focused input after the viewport got lower' }).toEqual([]);
            const problems: string[] = [];
            problems.push(...(await reachProblems(page, dock.getByTestId('status-head'), 'the status line')));
            for (const name of buttons) problems.push(...(await reachProblems(page, dock.getByRole('button', { name, exact: true }), name)));
            problems.push(...(await reachProblems(page, input, 'the input')));
            expect(problems, 'dock parts at 390x544').toEqual([]);
            await pageStands(page, '390x544');
        }

        test('Longest Word: the word input, the status line and the actions stay usable', async ({ page }) => {
            await register(page);
            await kickOff(page);
            const word = bestWord(await boardLetters(page));
            const input = page.getByTestId('dock').getByLabel('Your word');
            await withKeyboard(page, input, ['Lock in', 'Delete', 'Clear', 'No word']);
            await input.fill(word);
            await page.getByTestId('dock').getByRole('button', { name: 'Lock in', exact: true }).click();
            await expect(status(page)).toHaveText(`+${word.length * 2} points`);
        });

        test('Step by Step: the guess input, the status line and the actions stay usable', async ({ page }) => {
            await register(page);
            await kickOff(page);
            await tab(page, 'Step by Step');
            const input = page.getByTestId('dock').getByLabel('Your guess');
            await expect(input).toBeVisible();
            const puzzle = await stepPuzzle(page);
            await withKeyboard(page, input, ['Guess', 'Next step']);
            await input.fill(stepGuess(puzzle));
            await page.getByTestId('dock').getByRole('button', { name: 'Guess', exact: true }).click();
            await expect(status(page)).toHaveText('+20 points');
        });

        test('Associations: the column input, the status line and the actions stay usable', async ({ page }) => {
            await register(page);
            await kickOff(page);
            await tab(page, 'Associations');
            const puzzle = await associationsPuzzle(page);
            await page.getByRole('button', { name: 'Guess column A', exact: true }).click();
            const input = page.getByTestId('dock').getByLabel('Column A', { exact: true });
            await expect(input).toBeVisible();
            await withKeyboard(page, input, ['Guess', 'Cancel', 'Give up and reveal the answers']);
            await input.fill(puzzle.columns[0].typed);
            await page.getByTestId('dock').getByRole('button', { name: 'Guess', exact: true }).click();
            await expect(page.getByText(`Right, it’s ${puzzle.columns[0].answer}! +5.`)).toBeVisible();
        });

        test('Quickfire: the four options and Skip can be seen and tapped', async ({ page }) => {
            await register(page);
            await kickOff(page);
            await tab(page, 'Quickfire');
            await expect(page.getByTestId('question-number')).toHaveText('Question 1 of 10');
            await page.setViewportSize(KEYBOARD);
            await settle(page);
            const q = await quickfireQuestion(page);
            const problems: string[] = [];
            for (const option of q.options) problems.push(...(await reachProblems(page, quickfireOption(page, option), option)));
            problems.push(...(await reachProblems(page, page.getByTestId('dock').getByRole('button', { name: 'Skip', exact: true }), 'Skip')));
            expect(problems, 'Quickfire at 390x544').toEqual([]);
            await pageStands(page, 'Quickfire at 390x544');
            await quickfireOption(page, q.options[q.answer]).click();
            await expect(status(page)).toHaveText('Right, +10');
        });
    });

    test.describe('390x844 parity', () => {
        test.use(viewport({ width: 390, height: 844 }));

        // The stage keeps free exactly what the dock takes: with a board that fits, nothing scrolls and the dock ends
        // at the bottom of the screen, as it did as a fixed row.
        test('every round as it opens: nothing scrolls and the dock ends at the bottom of the screen', async ({ page }) => {
            const problems: string[] = [];
            await everyRound(page, async (where) => {
                // With the column input open the scroller grows by the sheet.
                if (where.includes('column A input open')) return;
                const inner = await (await stageScroll(page)).evaluate((el) => ({ scroll: el.scrollHeight, client: el.clientHeight }));
                if (inner.scroll > inner.client + 1) problems.push(`${where}: scrollHeight ${inner.scroll} > clientHeight ${inner.client}`);
                const dock = await boxOf(page.getByTestId('dock'), `${where}: dock`);
                if (Math.abs(dock.y + dock.height - 844) > 1) problems.push(`${where}: the dock ${describeBox(dock)} does not end at 844`);
            });
            expect(problems, 'rounds where the dock and the room kept for it differ').toEqual([]);
        });
    });

    for (const v of [{ width: 320, height: 640 }, ...[...DOCK_PHONES].reverse()]) {
        test.describe(`${size(v)} widths and targets`, () => {
            test.use(viewport(v));

            /** Anything wider than the screen, in the document or in the stage's scroller (it would scroll sideways itself). */
            async function widthProblems(page: Page, where: string): Promise<string[]> {
                const scroller = await (await stageScroll(page)).evaluate((el) => ({ scroll: el.scrollWidth, client: el.clientWidth }));
                const doc = await page.evaluate(() => ({ scroll: document.documentElement.scrollWidth, inner: window.innerWidth }));
                const problems: string[] = [];
                if (doc.scroll > doc.inner) problems.push(`${where}: document scrollWidth ${doc.scroll} > ${doc.inner}`);
                if (scroller.scroll > scroller.client) problems.push(`${where}: the stage's scroller scrolls sideways (${scroller.scroll} > ${scroller.client})`);
                return problems;
            }

            /**
             * Targets of the match under 48x48. Smaller on purpose, each held to its own floor: the six round tabs of
             * the phone rail are 45 px wide at 360 px (40 px below it, beside the report button), the Associations
             * tiles go down to 44 px high where 48 do not fit (lead decision 23), and below 360 px wide the rack's
             * letters are 43 px wide and the Associations column input beside Guess and Cancel is at least 44 px.
             */
            async function targetProblems(page: Page, where: string): Promise<string[]> {
                const narrow = v.width < 360;
                const floors: TargetFloor[] = [
                    { selector: '.hud [role="tab"]', width: v.width >= 390 ? 48 : narrow ? 40 : 44, height: 48 },
                    { selector: '.assoc button', width: 48, height: 44 },
                    ...(narrow
                        ? [
                              { selector: '[data-testid="rack"] button', width: 43, height: 48 },
                              { selector: '[data-testid="dock"] input', width: 44, height: 48 },
                          ]
                        : []),
                ];
                return (await smallTargets(page, 48, floors)).map((t) => `${where}: ${t}`);
            }

            test('the match: no horizontal overflow, the touch targets', async ({ page }) => {
                const problems: string[] = [];
                await everyRound(page, async (where) => {
                    problems.push(...(await widthProblems(page, where)), ...(await targetProblems(page, where)));
                });
                expect(problems, `the match at ${size(v)}`).toEqual([]);
            });

            test('a single play: no horizontal overflow, the touch targets, during play and once over', async ({ page }) => {
                await register(page);
                await startSingle(page, 'Connections');
                await expect(page.getByTestId('connections-title')).toBeVisible();
                await settle(page);
                const problems = [...(await widthProblems(page, 'during play')), ...(await targetProblems(page, 'during play'))];
                await playConnections(page);
                await settle(page);
                problems.push(...(await widthProblems(page, 'round over')), ...(await targetProblems(page, 'round over')));
                problems.push(...(await unreachable(page, PARTS.connections, 'round over')));
                expect(problems, `a single play at ${size(v)}`).toEqual([]);
            });
        });
    }
});

// Quickfire with the longest texts of the pack (issue #87: about 2 800 questions, the longest several lines on a phone),
// on the stubbed API, so every run asks the same ones. The latin-ext font faces arrive late on purpose: a letter such as
// š must not move its text when its font comes in. Above 640 px of height the board fits the stage; at less it scrolls
// inside the stage.
const LATIN_EXT = /[\u0100-\u024f]/;

type PackQuestion = Content['quickfire'][number];

/**
 * The shortest question without a latin-ext letter first (the one the board opens with), then the longest question
 * with a latin-ext option, the five longest questions, the question with the longest option and the one with the
 * longest answer (the dock names it).
 */
function longestQuestions(): PackQuestion[] {
    const longest = (size: (q: PackQuestion) => number, keep: (q: PackQuestion) => boolean = () => true): PackQuestion[] =>
        DATA.quickfire.filter(keep).sort((a, b) => size(b) - size(a) || a.key.localeCompare(b.key));
    const question = (q: PackQuestion) => q.question.length;
    const option = (q: PackQuestion) => Math.max(...q.options.map((o) => o.length));
    const answer = (q: PackQuestion) => q.options[q.answer].length;
    const plain = (q: PackQuestion) => ![q.question, ...q.options].some((t) => LATIN_EXT.test(t));
    const picks = [
        longest((q) => -question(q), plain)[0],
        longest(question, (q) => q.options.some((o) => LATIN_EXT.test(o)))[0],
        ...longest(question).slice(0, 5),
        longest(option)[0],
        longest(answer)[0],
    ];
    return [...new Map(picks.map((q) => [q.key, q])).values()];
}

/** The option the test taps: the longest wrong one, so a long text carries the wrong icon next to the right one. */
function tapped(q: PackQuestion): number {
    const wrong = [0, 1, 2, 3].filter((i) => i !== q.answer);
    return wrong.sort((a, b) => q.options[b].length - q.options[a].length)[0];
}

/** The match on /play with a stubbed Quickfire round that asks these questions in turn. */
async function openQuickfireWith(page: Page, questions: PackQuestion[]): Promise<void> {
    const at = (answered: number) => {
        const game = fixture<{ total: number; rounds: { quickfire: { view: Record<string, unknown> } } }>('current-game.json');
        const next = questions[answered % questions.length];
        game.rounds.quickfire.view = {
            index: answered,
            count: 10,
            question: next.question,
            options: next.options,
            answers: questions.slice(0, answered).map((q) => ({ question: q.question, options: q.options, chosen: tapped(q), correct: q.answer })),
            right: 0,
            done: false,
        };
        return game;
    };
    let answered = 0;
    await stubApi(page, signedInStubs({ 'GET /api/games/current': { json: at(0) }, 'POST /api/games/42/quickfire/answer': () => ({ json: at(++answered) }) }));
    await page.route(/latin-ext[^/]*\.woff2$/, async (route) => {
        await new Promise((done) => setTimeout(done, 1000));
        await route.continue();
    });
    await page.goto('/play');
    await tab(page, 'Quickfire');
    await expect(page.getByTestId('question-text')).toHaveText(questions[0].question);
}

/** What does not fit on the Quickfire board now. `folded`: the stage may scroll. */
async function quickfireProblems(page: Page, folded: boolean, where: string): Promise<string[]> {
    await stageScroll(page);
    const found = await page.evaluate((folded) => {
        const problems: string[] = [];
        const stage = document.querySelector('[data-testid="stage-scroll"]')!;
        const doc = document.documentElement;
        if (!folded && stage.scrollHeight > stage.clientHeight) problems.push(`the stage overflows by ${stage.scrollHeight - stage.clientHeight} px`);
        if (stage.scrollWidth > stage.clientWidth) problems.push(`the stage is ${stage.scrollWidth - stage.clientWidth} px too wide`);
        if (doc.scrollWidth > window.innerWidth || doc.scrollHeight > window.innerHeight) problems.push(`the page scrolls: ${doc.scrollWidth}x${doc.scrollHeight}`);
        // On a folded screen the dock is on screen once the scroller is at its end (it follows the board, #73).
        const was = stage.scrollTop;
        if (folded) stage.scrollTop = stage.scrollHeight;
        const dock = document.querySelector('[data-testid="dock"]')!.getBoundingClientRect();
        if (dock.bottom > window.innerHeight + 0.5) problems.push(`the dock ends at ${Math.round(dock.bottom)}`);
        stage.scrollTop = was;
        document.querySelectorAll('[data-testid="options"] button').forEach((button, i) => {
            const box = button.getBoundingClientRect();
            const card = button.querySelector('.kit-tile-front')!.getBoundingClientRect();
            if (box.height < 47.5) problems.push(`option ${i} is ${Math.round(box.height)} px high`);
            // The face sits 4 px above the button's bottom edge, on its lip.
            if (card.height > box.height - 3.5) problems.push(`option ${i} "${button.textContent?.trim()}" is ${Math.round(card.height)} px of text in a ${Math.round(box.height)} px tile`);
        });
        return problems;
    }, folded);
    return found.map((p) => `${where}: ${p}`);
}

test.describe('Quickfire with the longest pack texts', () => {
    for (const v of [
        // The narrowest phone: the narrowest board and dock.
        { width: 320, height: 700 },
        { width: 360, height: 640 },
        { width: 390, height: 844 },
        // The narrowest board above a phone: the rail and the side panel leave it under 300 px.
        { width: 1024, height: 768 },
        { width: 1280, height: 800 },
        { width: 390, height: 560 },
        { width: 844, height: 390 },
    ]) {
        test.describe(size(v), () => {
            test.use(viewport(v));

            test('every question and answer fits and nothing moves without a tap', async ({ page }) => {
                const questions = longestQuestions();
                expect(questions.some((q) => q.options.some((o) => LATIN_EXT.test(o))), 'a latin-ext option among them').toBe(true);
                const folded = v.height < 640;
                await openQuickfireWith(page, questions);
                await page.evaluate(() => document.fonts.ready.then(() => undefined));
                await settle(page);
                await watchLayoutShifts(page);

                const problems: string[] = [];
                for (const q of questions) {
                    await expect(page.getByTestId('question-text')).toHaveText(q.question, { timeout: 15_000 });
                    await settle(page);
                    problems.push(...(await quickfireProblems(page, folded, `${q.key} asked`)));
                    await quickfireOption(page, q.options[tapped(q)]).click();
                    await expect(status(page)).toHaveText('Wrong, -5');
                    await settle(page);
                    problems.push(...(await quickfireProblems(page, folded, `${q.key} answered`)));
                }
                // The last answer's pause: the next question comes.
                expect(questions.length, 'questions of one round').toBeLessThan(10);
                await expect(page.getByTestId('question-number')).toHaveText(`Question ${questions.length + 1} of 10`, { timeout: 15_000 });

                const shifts = (await layoutShifts(page)).filter((s) => !s.hadRecentInput);
                expect.soft(problems, `what does not fit at ${size(v)}`).toEqual([]);
                expect.soft(
                    shifts.map((s) => `${s.value.toFixed(4)} at ${Math.round(s.at)} ms [${s.sources.join(', ')}]`),
                    `layout shifts without recent input at ${size(v)}`,
                ).toEqual([]);
            });
        });
    }
});

interface Shift {
    value: number;
    hadRecentInput: boolean;
    at: number;
    sources: string[];
}

/**
 * Starts recording layout shifts from now on (buffered, so a shift queued in this frame is not lost; entries from
 * before the start, the page load, are left out).
 */
async function watchLayoutShifts(page: Page): Promise<void> {
    await page.evaluate(() => {
        const from = performance.now();
        const shifts: unknown[] = [];
        (window as unknown as { __layoutShifts: unknown[] }).__layoutShifts = shifts;
        const name = (node: Node | null): string => {
            const el = node instanceof Element ? node : node?.parentElement;
            if (!el) return '?';
            const owner = el.closest('[data-testid]');
            const label = el.getAttribute('aria-label') ?? (el.textContent ?? '').trim().slice(0, 24);
            return `${el.tagName.toLowerCase()}${owner ? ` in ${owner.getAttribute('data-testid')}` : ''} "${label}"`;
        };
        new PerformanceObserver((list) => {
            for (const entry of list.getEntries() as (PerformanceEntry & {
                value: number;
                hadRecentInput: boolean;
                sources?: { node: Node | null }[];
            })[]) {
                if (entry.startTime < from) continue;
                shifts.push({ value: entry.value, hadRecentInput: entry.hadRecentInput, at: entry.startTime - from, sources: (entry.sources ?? []).map((s) => name(s.node)) });
            }
        }).observe({ type: 'layout-shift', buffered: true });
    });
}

async function layoutShifts(page: Page): Promise<Shift[]> {
    // One more frame, so the observer has seen what the last action laid out.
    await settle(page);
    return page.evaluate(() => (window as unknown as { __layoutShifts: Shift[] }).__layoutShifts);
}

/**
 * The scripted actions, from Quickfire at question 1: all ten questions (right answers, a wrong one at 4 and a skip at
 * 7), each answer shown and then the next question after the pause; then Associations with all sixteen fields opened
 * one by one. `step` runs after each action with where it is.
 */
async function scriptedRound(page: Page, step: (where: string) => Promise<void>): Promise<void> {
    const number = page.getByTestId('question').getByTestId('question-number');
    for (let i = 1; i <= 10; i++) {
        await expect(number).toHaveText(`Question ${i} of 10`);
        await step(`Quickfire question ${i}`);
        const q = await quickfireQuestion(page);
        if (i === 7) {
            await page.getByTestId('dock').getByRole('button', { name: 'Skip', exact: true }).click();
            await expect(status(page)).toHaveText('Skipped');
        } else if (i === 4) {
            await quickfireOption(page, q.options[(q.answer + 1) % q.options.length]).click();
            await expect(status(page)).toHaveText('Wrong, -5');
        } else {
            await quickfireOption(page, q.options[q.answer]).click();
            await expect(status(page)).toHaveText('Right, +10');
        }
        await step(`Quickfire answer ${i}`);
    }
    // After the last pause the round result takes the dock.
    await expect(page.getByRole('button', { name: 'Next: Step by Step' })).toBeVisible();
    await step('Quickfire result');

    await tab(page, 'Associations');
    await expect(page.getByRole('button', { name: 'Open field A1' })).toBeVisible();
    await step('Associations');
    for (const row of [1, 2, 3, 4]) {
        for (const letter of ['A', 'B', 'C', 'D']) {
            await page.getByRole('button', { name: `Open field ${letter}${row}` }).click();
            await expect(page.getByTestId(`field-${letter}${row}`)).toHaveAttribute('data-state', 'open');
            await step(`Associations field ${letter}${row}`);
        }
    }
}

/** The characters of all seven clues of a puzzle, and of its longest one. */
const clueTotal = (puzzle: StepPuzzle): number => puzzle.steps.reduce((sum, clue) => sum + clue.length, 0);
const clueLongest = (puzzle: StepPuzzle): number => Math.max(...puzzle.steps.map((clue) => clue.length));

/** The generated puzzle that scores highest. */
function worstGenerated(score: (puzzle: StepPuzzle) => number): StepPuzzle {
    return DATA.steps.filter((puzzle) => puzzle.generated).reduce((worst, puzzle) => (score(puzzle) > score(worst) ? puzzle : worst));
}

/**
 * A stubbed Step by Step round of `puzzle` on step 7 with all seven clues open, on /play or, in a battle (its HUD is
 * taller), on /versus/play. During play it is the board at its tallest: a guess tried on an earlier step (its chip in
 * the dock or the side panel) and the guess input still there. `solved`: the round is over, won on step 7.
 */
async function openStepSeven(page: Page, puzzle: StepPuzzle, { battle = false, solved = false } = {}): Promise<void> {
    const game = fixture<{ id: number; rounds: { steps: { view: Record<string, unknown> } } }>(battle ? 'versus-game.json' : 'current-game.json');
    Object.assign(game.rounds.steps.view, { step: 7, worth: 8, clues: puzzle.steps, tried: ['Nobody At All'], guessed_this_step: false });
    if (solved) Object.assign(game.rounds.steps.view, { done: true, win: true, points: 8, answer: puzzle.answer });
    const current = { json: { ...game, now: Date.now() } };
    await stubApi(page, battle ? battleStubs({ 'GET /api/versus/current/game': current }) : signedInStubs({ 'GET /api/games/current': current }));
    await page.addInitScript(
        ({ id, duel }) => {
            localStorage.setItem('footy-tab', 'steps');
            localStorage.setItem(`footy-vs-${duel}`, 'true');
            localStorage.setItem(`footy-intro-${id}`, JSON.stringify(['longest_word', 'connections', 'quickfire', 'steps', 'associations']));
        },
        { id: game.id, duel: BATTLE.duelId },
    );
    await page.goto(battle ? '/versus/play' : '/play');
    // A battle opens on its first round.
    if (battle) await tab(page, 'Step by Step');
    await expect(page.getByTestId('clue')).toHaveText(puzzle.steps);
    if (solved) {
        await expect(page.getByTestId('steps-answer')).toHaveText(puzzle.answer);
    } else {
        await expect(page.getByTestId('dock').getByLabel('Your guess')).toBeVisible();
        await expect(page.getByTestId('tried')).toHaveText(['Nobody At All']);
    }
    await page.evaluate(() => document.fonts.ready.then(() => undefined));
    await settle(page);
}

/**
 * Puts the clues (and, once the round is over, the answer) of each puzzle in turn into the board on screen, all seven
 * cards open, and lists the puzzles for which the stage scrolls (beyond the dock's tried chip row, which takes nothing
 * from the board, #73) or a clue does not fit inside its card.
 */
async function puzzlesThatDoNotFit(page: Page, puzzles: StepPuzzle[]): Promise<string[]> {
    const extra = await dockExtra(page);
    return (await stageScroll(page)).evaluate(
        (stage, { list, extra }) => {
            const clues = [...stage.querySelectorAll<HTMLElement>('[data-testid="clue"]')];
            const answer = stage.querySelector<HTMLElement>('[data-testid="steps-answer"]');
            const found: string[] = [];
            for (const puzzle of list) {
                clues.forEach((clue, i) => (clue.textContent = puzzle.steps[i]));
                if (answer) answer.textContent = puzzle.answer;
                const over = stage.scrollHeight - stage.clientHeight - extra;
                if (over > 1) found.push(`${puzzle.key}: the stage scrolls by ${over} px`);
                for (const [i, clue] of clues.entries()) {
                    const text = clue.getBoundingClientRect();
                    const card = clue.parentElement!.getBoundingClientRect();
                    if (text.top < card.top - 0.5 || text.bottom > card.bottom + 0.5) found.push(`${puzzle.key}: clue ${i + 1} runs out of its card`);
                }
            }
            return found;
        },
        { list: puzzles.map(({ key, steps, answer }) => ({ key, steps, answer })), extra },
    );
}

// Generated Step by Step clues (#88) are longer than the hand-written ones: they wrap to two lines on a phone and to
// three beside the side panel at 1024 px. From 844 px of height on a phone, and at the larger sizes, the board still
// fits the stage with all seven open, in a match and in a battle.
test.describe('Step by Step with long clues', () => {
    for (const v of [
        { width: 390, height: 844 },
        { width: 768, height: 1024 },
        { width: 1024, height: 844 },
        { width: 1280, height: 800 },
    ]) {
        test.describe(size(v), () => {
            test.use(viewport(v));

            for (const [what, score] of [
                ['the most clue text', clueTotal],
                ['the longest clue', clueLongest],
            ] as const) {
                test(`step 7 of the generated puzzle with ${what}: the board fits the stage`, async ({ page }) => {
                    const puzzle = worstGenerated(score);
                    await openStepSeven(page, puzzle);
                    expect(await fitProblems(page, v, puzzle.key), `${puzzle.key} does not fit at ${size(v)}`).toEqual([]);
                });
            }

            for (const [what, options] of [
                ['step 7 of a match', {}],
                ['step 7 of a battle', { battle: true }],
                ['a round solved on step 7', { solved: true }],
            ] as const) {
                test(`${what}, every published puzzle: the stage does not scroll and every clue stays in its card`, async ({ page }) => {
                    await openStepSeven(page, worstGenerated(clueTotal), options);
                    expect(await puzzlesThatDoNotFit(page, DATA.steps), `puzzles that do not fit at ${size(v)}`).toEqual([]);
                });
            }
        });
    }
});

// The notifications bell (issue #37): at the top right of every signed-in screen and in the match HUD, at least 48x48,
// over no other control. The shell screens run on the stubbed API, the matches on the real one.

/** Every visible button, link, input and tab that the box of `bell` lies over, described for the failure message. */
async function controlsUnder(page: Page): Promise<string[]> {
    return page.evaluate(() => {
        const bell = document.querySelector<HTMLElement>('button[aria-label="Notifications"]')!;
        const mine = bell.getBoundingClientRect();
        const found: string[] = [];
        for (const el of document.querySelectorAll<HTMLElement>('button, a[href], input, [role="tab"]')) {
            if (el === bell || bell.contains(el)) continue;
            const style = getComputedStyle(el);
            if (style.display === 'none' || style.visibility === 'hidden') continue;
            const box = el.getBoundingClientRect();
            if (box.width === 0 || box.height === 0) continue;
            const overlaps = box.left < mine.right - 0.5 && mine.left < box.right - 0.5 && box.top < mine.bottom - 0.5 && mine.top < box.bottom - 0.5;
            if (overlaps) found.push(`${el.tagName.toLowerCase()} "${el.getAttribute('aria-label') ?? el.textContent?.trim().slice(0, 30) ?? ''}"`);
        }
        return found;
    });
}

/** The bell is shown, 48x48 or more, within 32 px of the top and right edges, and over no other control. */
async function expectBellPlaced(page: Page, v: { width: number; height: number }, where: string): Promise<void> {
    const bell = page.getByRole('button', { name: 'Notifications' });
    await expect(bell, `${where}: the bell`).toBeVisible();
    await expect(bell, `${where}: one bell`).toHaveCount(1);
    const box = await boxOf(bell, `${where}: bell`);
    expect(box.width, `${where}: bell width`).toBeGreaterThanOrEqual(48);
    expect(box.height, `${where}: bell height`).toBeGreaterThanOrEqual(48);
    expect(box.y, `${where}: bell top ${describeBox(box)}`).toBeLessThanOrEqual(32);
    expect(v.width - (box.x + box.width), `${where}: bell right gap ${describeBox(box)}`).toBeLessThanOrEqual(32);
    expect(v.width - (box.x + box.width), `${where}: bell is inside the viewport`).toBeGreaterThanOrEqual(0);
    expect(await controlsUnder(page), `${where}: controls under the bell`).toEqual([]);
}

test.describe('notifications bell', () => {
    for (const v of [
        { width: 390, height: 844 },
        { width: 1280, height: 800 },
    ]) {
        test.describe(size(v), () => {
            test.use(viewport(v));

            for (const screen of SCREENS.filter((s) => !s.guest)) {
                test(`${screen.name}: the bell is at the top right`, async ({ page }) => {
                    await openScreen(page, screen);
                    await expectBellPlaced(page, v, screen.name);
                });
            }

            for (const screen of SCREENS.filter((s) => s.guest)) {
                test(`${screen.name}: no bell`, async ({ page }) => {
                    await openScreen(page, screen);
                    await expect(page.getByRole('button', { name: 'Notifications' })).toHaveCount(0);
                });
            }

            test('the match HUD has the bell', async ({ page }) => {
                await register(page);
                await kickOff(page);
                await expectBellPlaced(page, v, '/play');
                await expect(page.getByTestId('player-name')).toBeVisible();
            });

            test('the HUD of a single play has the bell', async ({ page }) => {
                await register(page);
                await startSingle(page, 'Quickfire');
                await expectBellPlaced(page, v, '/games/quickfire/play');
            });

            test('the open list with an actionable row: its targets are touchable and inside, and no invite banner lies over it', async ({ page }) => {
                const row = {
                    id: '0194f8a0-0000-7000-8000-000000000072',
                    type: 'friend_request',
                    text: 'Jo Striker sent you a friend request.',
                    data: { request_id: 41, user_id: 8 },
                    actions: ['accept', 'decline'],
                    link: '/friends?tab=requests',
                    created_at: '2026-01-15T19:12:00+00:00',
                    read_at: '2026-01-15T19:30:00+00:00',
                };
                await stubApi(
                    page,
                    signedInStubs({ 'GET /api/notifications': { json: { data: [row], unread: 0 } }, 'GET /api/versus/current': inviteStub('opponent', 12) }),
                );
                await page.goto('/');
                await expect(page.getByRole('link', { name: 'Continue match' })).toBeVisible();
                const banner = page.getByTestId('invite-banner');
                await expect(banner).toBeVisible();
                await page.getByRole('button', { name: 'Notifications' }).click();
                const list = page.getByRole('dialog', { name: 'Notifications', exact: true });
                await expect(list.getByTestId('notification')).toHaveCount(1);
                await expect(banner, 'the invite banner over the open list').toHaveCount(0);

                const targets: [string, Locator][] = [
                    ['the body link', list.getByTestId('notification-open')],
                    ['Accept', list.getByRole('button', { name: 'Accept', exact: true })],
                    ['Decline', list.getByRole('button', { name: 'Decline', exact: true })],
                    ['Delete notification', list.getByRole('button', { name: 'Delete notification', exact: true })],
                    ['Delete all', list.getByRole('button', { name: 'Delete all', exact: true })],
                ];
                for (const [name, locator] of targets) {
                    const box = await boxOf(locator, name);
                    expect(box.height, `${name} height`).toBeGreaterThanOrEqual(48);
                    expect(box.width, `${name} width`).toBeGreaterThanOrEqual(48);
                    expect(outside(box, v.width, v.height), `${name} ${describeBox(box)} outside the viewport`).toEqual([]);
                }
                await noOverflow(page, 'the open notification list');
                expect(await list.evaluate((el) => el.scrollWidth - el.clientWidth), 'horizontal overflow of the sheet').toBeLessThanOrEqual(0);

                await list.getByRole('button', { name: 'Close' }).click();
                await expect(banner, 'the banner is back once the list is closed').toBeVisible();
            });
        });
    }

    // The HUD folds to fewer rows on a short screen and gets one more button: the bell fits in each layout.
    for (const v of [
        { width: 360, height: 640 },
        { width: 360, height: 560 },
        { width: 844, height: 390 },
        { width: 768, height: 1024 },
    ]) {
        test.describe(`${size(v)} HUD`, () => {
            test.use(viewport(v));

            test('the bell fits in the match HUD', async ({ page }) => {
                await openMatch(page);
                const bell = page.getByRole('button', { name: 'Notifications' });
                await expect(bell).toBeVisible();
                const box = await boxOf(bell, 'bell');
                expect(box.height, 'bell height').toBeGreaterThanOrEqual(44);
                expect(outside(box, v.width, v.height), `bell ${describeBox(box)} outside the viewport`).toEqual([]);
                expect(await controlsUnder(page), 'controls under the bell').toEqual([]);
                const widths = await page.evaluate(() => ({ scroll: document.documentElement.scrollWidth, inner: window.innerWidth }));
                expect(widths.scroll, 'scrollWidth of the match').toBeLessThanOrEqual(widths.inner);
            });
        });
    }
});

// Versus mode (issue #39) on the stubbed API (fixtures/versus-current.json, versus-game.json) and the fake socket: the
// Versus page, a battle's HUD with the opponent's bug and Forfeit, the result, and the invite banner over Home, the
// match and the battle. No horizontal overflow, no scroll while playing, the controls at least 48 px (44 on the phone
// held short, where the HUD folds as the bell's does) and the banner clear of the bell.

const VERSUS_VIEWPORTS = [
    { width: 360, height: 640 },
    { width: 390, height: 844 },
    { width: 768, height: 1024 },
    { width: 1280, height: 800 },
    { width: 390, height: 560 },
    { width: 844, height: 390 },
];

/** The smallest touch target for a viewport: 48 px, 44 px on the short HUD folds (CLAUDE.md: the bell is 44 px there). */
function minTarget(v: { width: number; height: number }): number {
    return v.height < 640 && v.width < 1024 ? 44 : 48;
}

/** The battle of fixtures/versus-current.json as openBattleResult finishes it. */
interface ResultDuel {
    status: string;
    finished_at_ms: number | null;
    me: { name: string; total: number; finished: boolean; rounds: Record<string, { score: number; completed: boolean }> };
    opponent: { name: string; total: number; finished: boolean; rounds: Record<string, { score: number; completed: boolean }> };
    result: object | null;
}

/**
 * /versus/play on the finished battle, Full Time tab: the result with both players' rounds. `tweak` changes the
 * finished battle before it is served (names, the result).
 */
async function openBattleResult(page: Page, extra: Stubs = {}, tweak?: (duel: ResultDuel) => void): Promise<void> {
    const current = fixture<{ duel: Record<string, unknown> }>('versus-current.json');
    const duel = structuredClone(current.duel) as unknown as ResultDuel;
    const mine: Record<string, number> = { longest_word: 14, connections: 16, quickfire: 40, steps: 20, associations: 30 };
    for (const [key, score] of Object.entries(mine)) Object.assign(duel.me.rounds[key], { score, completed: true });
    duel.me.total = Object.values(mine).reduce((sum, n) => sum + n, 0);
    duel.me.finished = true;
    duel.opponent.finished = true;
    for (const key of Object.keys(duel.opponent.rounds)) duel.opponent.rounds[key].completed = true;
    duel.status = 'finished';
    duel.finished_at_ms = 1795875860000;
    duel.result = { outcome: 'win', reason: 'completed', winner_id: BATTLE.me, forfeited_by: null };
    tweak?.(duel);
    const game = { ...fixture<object>('finished-game-played.json'), id: BATTLE.gameId, mode: 'versus', versus: duel };
    await stubApi(page, signedInStubs({ 'GET /api/versus/current/game': { json: game }, ...extra }));
    await page.addInitScript((id) => localStorage.setItem(`footy-vs-${id}`, 'true'), BATTLE.duelId);
    await page.goto('/versus/play');
    const fullTime = page.getByRole('tab', { name: 'Full Time', exact: true });
    await expect(fullTime).toBeVisible();
    // The banner of an open invite sits over the rail's first tabs at the top of a phone: the tab is pressed in code.
    await fullTime.evaluate((el) => (el as HTMLElement).click());
    await expect(page.getByTestId('versus-result')).toBeVisible();
}

/** /versus/play on the battle in progress, no VS intro. */
async function openBattle(page: Page, extra: Stubs = {}): Promise<void> {
    await stubApi(page, battleStubs(extra));
    await page.addInitScript((id) => localStorage.setItem(`footy-vs-${id}`, 'true'), BATTLE.duelId);
    await page.goto('/versus/play');
    await expect(page).toHaveURL(/\/versus\/play$/);
    await expect(page.getByTestId('versus-intro')).toHaveCount(0);
    await expectGameLoaded(page);
    await expect(page.getByTestId('opponent-bug')).toBeVisible();
}

async function noOverflow(page: Page, where: string): Promise<void> {
    const widths = await page.evaluate(() => ({ scroll: document.documentElement.scrollWidth, inner: window.innerWidth }));
    expect(widths.scroll, `scrollWidth of ${where}`).toBeLessThanOrEqual(widths.inner);
}

for (const v of VERSUS_VIEWPORTS) {
    test.describe(`versus ${size(v)}`, () => {
        test.use(viewport(v));

        test('the Versus page: no overflow, the ID, the form and the History link are touchable', async ({ page }) => {
            await stubApi(page, signedInStubs({ 'GET /api/me/versus/stats': { json: { played: 3, won: 2, drawn: 0, lost: 1, points: 140 } } }));
            await page.goto('/versus');
            await expect(page.getByTestId('player-id')).toHaveText(String(BATTLE.me));
            await expect(page.getByTestId('versus-stat-played').locator('dd')).toHaveText('3');
            await noOverflow(page, '/versus');
            const targets: [string, Locator][] = [
                ['Copy', page.getByTestId('player-id-copy')],
                ['the email or ID field', page.getByLabel('Email or player ID')],
                ['Challenge', page.getByRole('button', { name: 'Challenge', exact: true })],
                ['History', page.getByRole('link', { name: 'History' })],
            ];
            for (const [name, locator] of targets) {
                const box = await boxOf(locator, name);
                expect(box.height, `${name} height`).toBeGreaterThanOrEqual(minTarget(v));
                expect(box.width, `${name} width`).toBeGreaterThanOrEqual(minTarget(v));
            }
            expect(await smallTargets(page), 'targets under 44x44').toEqual([]);
        });

        test('a battle: both score bugs, Forfeit and the bell fit; no overflow, the page does not scroll, the dock is in view', async ({ page }) => {
            await openBattle(page);
            await expect(page.getByTestId('player-name')).toHaveText('Sam Keeper');
            await expect(page.getByTestId('opponent-name')).toHaveText('Jo Striker');
            await expect(page.getByTestId('opponent-score')).toHaveText('30');
            await expect(page.getByTestId('opponent-round-longest_word')).toHaveAttribute('data-done', 'true');
            await expect(page.getByTestId('opponent-round-quickfire')).toHaveAttribute('data-done', 'false');
            await noOverflow(page, 'a battle');
            const metrics = await page.evaluate(() => ({ scrollHeight: document.documentElement.scrollHeight, inner: window.innerHeight }));
            expect(metrics.scrollHeight, 'document scrollHeight').toBeLessThanOrEqual(metrics.inner);

            // Both bugs and the opponent's pips are inside the viewport and do not overlap each other.
            const mine = await boxOf(page.getByTestId('player-name'), 'own name');
            const theirs = await boxOf(page.getByTestId('opponent-bug'), 'opponent bug');
            expect(outside(mine, v.width, v.height), `own name ${describeBox(mine)} outside the viewport`).toEqual([]);
            expect(outside(theirs, v.width, v.height), `opponent bug ${describeBox(theirs)} outside the viewport`).toEqual([]);
            const apart = mine.x + mine.width <= theirs.x + 0.5 || theirs.x + theirs.width <= mine.x + 0.5 || mine.y + mine.height <= theirs.y + 0.5 || theirs.y + theirs.height <= mine.y + 0.5;
            expect(apart, `own name ${describeBox(mine)} and opponent bug ${describeBox(theirs)} overlap`).toBe(true);
            await expect(page.getByTestId('opponent-round-quickfire')).toBeVisible();

            const forfeit = await boxOf(page.getByTestId('hud-forfeit'), 'Forfeit');
            expect(forfeit.height, 'Forfeit height').toBeGreaterThanOrEqual(minTarget(v));
            expect(forfeit.width, 'Forfeit width').toBeGreaterThanOrEqual(minTarget(v));
            expect(outside(forfeit, v.width, v.height), `Forfeit ${describeBox(forfeit)} outside the viewport`).toEqual([]);
            const bell = await boxOf(page.getByRole('button', { name: 'Notifications' }), 'bell');
            expect(bell.height, 'bell height').toBeGreaterThanOrEqual(44);
            expect(outside(bell, v.width, v.height), `bell ${describeBox(bell)} outside the viewport`).toEqual([]);
            expect(await controlsUnder(page), 'controls under the bell').toEqual([]);

            // The dock follows the board in the stage's scroller (#73): on screen as the battle opens above 640 px of
            // height, and with the scroller at its end on every screen.
            await expect((await stageScroll(page)).getByTestId('dock')).toHaveCount(1);
            if (v.height > 640) expect(await coverProblems(page.getByTestId('dock'), 'dock'), 'the dock as the battle opens').toEqual([]);
            const was = await scrollStage(page, 'end');
            expect(await coverProblems(page.getByTestId('dock'), 'dock'), 'the dock with the scroller at its end').toEqual([]);
            await scrollStage(page, was);
            // The rail's six tabs are 40 px wide on a 390x560 phone in the solo match as well (not new in a battle).
            const small = (await smallTargets(page)).filter((t) => !/^button "(Longest Word|Connections|Quickfire|Step by Step|Associations|Full Time)"/.test(t));
            expect(small, 'targets under 44x44').toEqual([]);
        });

        test('the line under the HUD (a disconnected opponent) fits, lies over nothing and shifts nothing out of the viewport', async ({ page }) => {
            const current = fixture<{ duel: Record<string, unknown> & { opponent: Record<string, unknown> } }>('versus-current.json').duel;
            const away = () => ({ ...current, opponent: { ...current.opponent, away_until_ms: Date.now() + 25_000 } });
            await openBattle(page, {
                'GET /api/versus/current': () => ({ json: { invite: null, duel: away(), now: Date.now(), heartbeat_ms: 3000 } }),
                'GET /api/versus/current/game': () => ({ json: { ...fixture<object>('versus-game.json'), now: Date.now(), versus: away() } }),
            });
            const notice = page.getByTestId('versus-notice');
            await expect(notice).toContainText('Jo Striker disconnected');
            await expect(page.getByTestId('opponent-bug')).toHaveAttribute('data-away', 'true');
            const box = await boxOf(notice, 'the notice');
            expect(outside(box, v.width, v.height), `notice ${describeBox(box)} outside the viewport`).toEqual([]);
            await noOverflow(page, 'a battle with a notice');
            const metrics = await page.evaluate(() => ({ scrollHeight: document.documentElement.scrollHeight, inner: window.innerHeight }));
            expect(metrics.scrollHeight, 'document scrollHeight').toBeLessThanOrEqual(metrics.inner);

            // The notice is a line of its own (#73): over no control or score bug of the HUD and not over the board.
            await scrollStage(page, 0);
            const covered = await notice.evaluate((el) => {
                const mine = el.getBoundingClientRect();
                const found: string[] = [];
                for (const other of document.querySelectorAll('header.hud button, header.hud a, header.hud [role="tab"], header.hud .hud-bug, [data-testid="opponent-bug"], [data-testid="board"]')) {
                    const box = other.getBoundingClientRect();
                    if (box.width === 0 || box.height === 0 || el.contains(other)) continue;
                    if (box.left < mine.right - 0.5 && mine.left < box.right - 0.5 && box.top < mine.bottom - 0.5 && mine.top < box.bottom - 0.5) {
                        found.push(`${other.getAttribute('data-testid') ?? other.getAttribute('aria-label') ?? other.textContent?.trim().slice(0, 30)}`);
                    }
                }
                return found;
            });
            expect(covered, 'what the notice lies over').toEqual([]);
            await scrollStage(page, 'end');
            expect(await coverProblems(page.getByTestId('dock'), 'dock'), 'the dock with the scroller at its end').toEqual([]);
        });

        test('the result: no overflow, both totals and every round show, Rematch is touchable', async ({ page }) => {
            await openBattleResult(page);
            const result = page.getByTestId('versus-result');
            await expect(result.getByTestId('versus-headline')).toHaveText('Sam Keeper wins.');
            await expect(result.getByTestId('versus-total-me')).toBeVisible();
            await expect(result.getByTestId('versus-total-opponent')).toBeVisible();
            for (const round of ['longest_word', 'connections', 'quickfire', 'steps', 'associations']) {
                await expect(result.getByTestId(`versus-round-${round}`)).toBeVisible();
            }
            await noOverflow(page, 'the result');
            const rematch = page.getByTestId('versus-rematch');
            await rematch.scrollIntoViewIfNeeded();
            const box = await boxOf(rematch, 'Rematch');
            expect(box.height, 'Rematch height').toBeGreaterThanOrEqual(minTarget(v));
            expect(box.width, 'Rematch width').toBeGreaterThanOrEqual(minTarget(v));
            expect(outside(box, v.width, v.height), `Rematch ${describeBox(box)} outside the viewport`).toEqual([]);
            // The own bug and the opponent's bug are still there on the Full Time tab (the scoreboard shows on the result).
            await expect(page.getByTestId('player-name')).toBeVisible();
            await expect(page.getByTestId('opponent-bug')).toBeVisible();
        });

        for (const [name, role, buttons] of [
            ['incoming', 'opponent', ['invite-accept', 'invite-decline']],
            ['outgoing', 'challenger', ['invite-cancel']],
        ] as const) {
            for (const where of ['/', '/play', '/versus/play']) {
                test(`the ${name} invite banner on ${where}: inside the viewport, clear of the bell, its buttons touchable`, async ({ page }) => {
                    const extra: Stubs = { 'GET /api/versus/current': inviteStub(role) };
                    if (where === '/versus/play') {
                        // A Rematch invite arrives while the finished battle's result is on screen.
                        await openBattleResult(page, extra);
                    } else {
                        await stubApi(page, signedInStubs(extra));
                        await page.goto(where);
                        if (where === '/play') await expectGameLoaded(page);
                        else await expect(page.getByRole('link', { name: 'Continue match' })).toBeVisible();
                    }
                    const banner = page.getByTestId('invite-banner');
                    await expect(banner).toBeVisible();
                    await expect(banner).toHaveAttribute('data-variant', name);
                    await expect(banner.getByTestId('invite-countdown')).toHaveText(/^(5\d|60)$/);
                    const box = await boxOf(banner, 'banner');
                    expect(outside(box, v.width, v.height), `banner ${describeBox(box)} outside the viewport`).toEqual([]);
                    expect(box.y, 'the banner is at the top').toBeLessThanOrEqual(16);
                    const bell = await boxOf(page.getByRole('button', { name: 'Notifications' }), 'bell');
                    const meets = box.x < bell.x + bell.width && bell.x < box.x + box.width && box.y < bell.y + bell.height && bell.y < box.y + box.height;
                    expect(meets, `banner ${describeBox(box)} meets the bell ${describeBox(bell)}`).toBe(false);
                    for (const id of buttons) {
                        const b = await boxOf(banner.getByTestId(id), id);
                        expect(b.height, `${id} height`).toBeGreaterThanOrEqual(48);
                        expect(b.width, `${id} width`).toBeGreaterThanOrEqual(48);
                        expect(outside(b, v.width, v.height), `${id} ${describeBox(b)} outside the viewport`).toEqual([]);
                    }
                    await noOverflow(page, `the banner on ${where}`);
                });
            }
        }
    });
}

// A 30-character player name (issue #61) on the stubbed API: every screen that shows names, with every name in the
// fixtures replaced by one of 30 characters. "W" is the widest letter, so 30 of them in one word is the hardest case: it
// cannot break at a space. Nothing overflows; a name that ends in an ellipsis carries the full name as its title, and
// a name in running text (the confirm, the toast, the notification, the result headline) wraps inside its box.

/** The signed-in player's name, and both players' in a battle. */
const WIDE_NAME = 'W'.repeat(30);

/** The other players' names: 30 characters each, distinct per row. */
function wideName(n: number): string {
    return `${'W'.repeat(29)}${n % 10}`;
}

const WIDE_NAMES: readonly string[] = [WIDE_NAME, ...Array.from({ length: 10 }, (_, n) => wideName(n))];

/** The signedInStubs entries that carry a player name, with the names replaced by 30-character ones. `extra` wins. */
function wideOverrides(extra: Stubs = {}): Stubs {
    const me = fixture<{ user: { name: string } }>('me.json');
    me.user.name = WIDE_NAME;
    const board = (file: string) => {
        const rows = fixture<{ data: { name: string; is_me: boolean }[] }>(file);
        rows.data.forEach((row, n) => (row.name = row.is_me ? WIDE_NAME : wideName(n)));
        return rows;
    };
    const friends = fixture<{ friends: { name: string }[] }>('friends.json');
    friends.friends.forEach((friend, n) => (friend.name = wideName(n)));
    const requests = fixture<{ incoming: { user: { name: string } }[]; outgoing: { user: { name: string } }[] }>('friend-requests.json');
    [...requests.incoming, ...requests.outgoing].forEach((request, n) => (request.user.name = wideName(n + 5)));
    return {
        'GET /api/auth/me': { json: me },
        'GET /api/leaderboard': { json: board('leaderboard.json') },
        'GET /api/single-games/quickfire/leaderboard': { json: board('single-leaderboard.json') },
        'GET /api/friends': { json: friends },
        'GET /api/friends/requests': { json: requests },
        ...extra,
    };
}

/** The battle of fixtures/versus-current.json between two players named WIDE_NAME; `away` disconnects the opponent. */
function wideDuel(away = false): Record<string, unknown> {
    const duel = structuredClone(fixture<{ duel: { me: { name: string }; opponent: { name: string; away_until_ms: number | null } } }>('versus-current.json').duel);
    duel.me.name = WIDE_NAME;
    duel.opponent.name = WIDE_NAME;
    if (away) duel.opponent.away_until_ms = Date.now() + 25_000;
    return duel;
}

/** The openBattle stubs of a battle between two players named WIDE_NAME. */
function wideBattle(away = false): Stubs {
    return wideOverrides({
        'GET /api/versus/current': () => ({ json: { invite: null, duel: wideDuel(away), now: Date.now(), heartbeat_ms: 3000 } }),
        'GET /api/versus/current/game': () => ({ json: { ...fixture<object>('versus-game.json'), now: Date.now(), versus: wideDuel(away) } }),
        [`GET /api/versus/duels/${BATTLE.duelId}`]: () => ({ json: { ...wideDuel(away), now: Date.now() } }),
    });
}

/** A pending invite between two players named WIDE_NAME (`role` is the caller's side), as inviteStub without the names. */
function wideInvite(role: 'challenger' | 'opponent'): (request: unknown) => Stub {
    return () => {
        const now = Date.now();
        const other = { id: BATTLE.opponent, name: WIDE_NAME };
        const me = { id: BATTLE.me, name: WIDE_NAME };
        const challenger = role === 'challenger' ? me : other;
        const opponent = role === 'challenger' ? other : me;
        const invite = { id: 5, status: 'pending', role, challenger, opponent, expires_at_ms: now + 60_000, duel_id: null };
        return { json: { invite, duel: null, now, heartbeat_ms: 3000 } };
    };
}

/**
 * Every visible element whose text is one of `names`, that ends in an ellipsis or is line-clamped, and that is cut (its
 * content is wider or taller than its box), without the full name as its title; described for the failure message.
 */
async function cutNamesWithoutTitle(page: Page, names: readonly string[] = WIDE_NAMES): Promise<string[]> {
    return page.evaluate((names) => {
        const found: string[] = [];
        for (const el of document.querySelectorAll<HTMLElement>('body *')) {
            const text = el.textContent?.trim() ?? '';
            if (!names.includes(text)) continue;
            const style = getComputedStyle(el);
            if (style.display === 'none' || style.visibility === 'hidden') continue;
            const box = el.getBoundingClientRect();
            if (box.width === 0 || box.height === 0) continue;
            const clamp = style.getPropertyValue('-webkit-line-clamp');
            if (style.textOverflow !== 'ellipsis' && (clamp === '' || clamp === 'none')) continue;
            if (el.scrollWidth <= el.clientWidth && el.scrollHeight <= el.clientHeight) continue;
            if (el.title === text) continue;
            const owner = el.closest('[data-testid]')?.getAttribute('data-testid') ?? '';
            found.push(`${el.tagName.toLowerCase()}.${el.className} in ${owner || 'the page'}: title "${el.title}"`);
        }
        return found;
    }, names);
}

/** The text of `locator` wraps inside its box (nothing wider than the box) and the box is inside the viewport's width. */
async function expectWraps(locator: Locator, v: { width: number; height: number }, what: string): Promise<void> {
    await expect(locator, what).toBeVisible();
    const fit = await locator.evaluate((el) => ({ scroll: el.scrollWidth, client: el.clientWidth }));
    expect(fit.scroll, `${what}: content width over the box`).toBeLessThanOrEqual(fit.client);
    const box = await boxOf(locator, what);
    const edges = outside(box, v.width, v.height).filter((edge) => edge.startsWith('left') || edge.startsWith('right'));
    expect(edges, `${what} ${describeBox(box)} past the viewport's sides`).toEqual([]);
}

/** The name element carries the full name as its title and is cut (its text is wider than its box). */
async function expectCutWithTitle(locator: Locator, what: string): Promise<void> {
    await expect(locator, what).toHaveText(WIDE_NAME);
    await expect(locator, `${what}: title`).toHaveAttribute('title', WIDE_NAME);
    const fit = await locator.evaluate((el) => ({ scroll: el.scrollWidth, client: el.clientWidth }));
    expect(fit.scroll, `${what} is cut`).toBeGreaterThan(fit.client);
}

async function noDocumentScroll(page: Page, where: string): Promise<void> {
    const metrics = await page.evaluate(() => ({ scrollHeight: document.documentElement.scrollHeight, inner: window.innerHeight }));
    expect(metrics.scrollHeight, `document scrollHeight of ${where}`).toBeLessThanOrEqual(metrics.inner);
}

test.describe('a 30-character name', () => {
    const SHELL: { name: string; path: string; ready: (page: Page) => Locator }[] = [
        { name: 'Home', path: '/', ready: (page) => page.getByTestId('top-row').first() },
        { name: 'Leaderboard', path: '/leaderboard', ready: (page) => page.getByTestId('leaderboard-row').first() },
        { name: 'Quickfire leaderboard', path: '/games/quickfire/leaderboard', ready: (page) => page.getByTestId('leaderboard-row').first() },
        { name: 'Account', path: '/account', ready: (page) => page.getByTestId('account-name') },
        { name: 'Friends', path: '/friends', ready: (page) => page.getByRole('button', { name: 'Remove' }).first() },
    ];

    for (const v of VIEWPORTS) {
        test.describe(size(v), () => {
            test.use(viewport(v));

            for (const screen of SHELL) {
                test(`${screen.name}: no overflow, every cut name has its title`, async ({ page }) => {
                    await stubApi(page, signedInStubs(wideOverrides()));
                    await page.goto(screen.path);
                    await expect(screen.ready(page)).toBeVisible();
                    await expect(page.getByTestId('loading')).toHaveCount(0);
                    // The stubbed names are on screen (the Account page shows only the player's own).
                    await expect(page.getByText(/^W{29}[W0-9]$/).first()).toBeVisible();
                    await noOverflow(page, screen.name);
                    expect(await cutNamesWithoutTitle(page), `cut names without a title on ${screen.name}`).toEqual([]);
                    if (screen.path === '/account') await expectWraps(page.getByTestId('account-name'), v, 'the Profile card name');
                });
            }

            test('Friends, Requests tab: no overflow, the names wrap', async ({ page }) => {
                await stubApi(page, signedInStubs(wideOverrides()));
                await page.goto('/friends');
                await page.getByRole('tab', { name: 'Requests', exact: true }).click();
                await expect(page.getByRole('button', { name: 'Accept' })).toBeVisible();
                await noOverflow(page, 'the Requests tab');
                expect(await cutNamesWithoutTitle(page), 'cut names without a title on the Requests tab').toEqual([]);
                // The first match is the row's name; the buttons repeat it for assistive tech only.
                for (const name of [wideName(5), wideName(6)]) await expectWraps(page.getByText(name, { exact: true }).first(), v, `request from ${name}`);
            });

            test('Friends: the Remove confirm and the toast after it wrap the name inside the screen', async ({ page }) => {
                await stubApi(page, signedInStubs(wideOverrides({ 'DELETE /api/friends/12': { status: 204 } })));
                await page.goto('/friends');
                const friend = wideName(0);
                await expectWraps(page.getByText(friend, { exact: true }).first(), v, 'the friend name');
                await page.getByRole('button', { name: `Remove ${friend}` }).click();
                const dialog = page.getByRole('dialog');
                // The visible copy of the question; the dialog's heading holds it for assistive tech only (sr-only).
                await expectWraps(dialog.locator('p').filter({ hasText: `Remove ${friend} from your friends?` }), v, 'the confirm question');
                await noOverflow(page, 'the confirm');
                await dialog.getByRole('button', { name: 'Remove', exact: true }).click();
                const toast = page.getByText(`${friend} is no longer your friend.`);
                await expectWraps(toast, v, 'the toast text');
                const dismiss = await boxOf(page.getByRole('button', { name: 'Dismiss' }), 'Dismiss');
                expect(outside(dismiss, v.width, v.height), `Dismiss ${describeBox(dismiss)} outside the viewport`).toEqual([]);
                await noOverflow(page, 'the toast');
            });

            test('the notification list: a text with a 30-character name wraps', async ({ page }) => {
                const text = `${WIDE_NAME} challenged you.`;
                const item = { id: '0194f8a0-0000-7000-8000-000000000061', type: 'invite', text, data: {}, created_at: '2026-01-15T19:12:00+00:00', read_at: null };
                await stubApi(
                    page,
                    signedInStubs(
                        wideOverrides({
                            'GET /api/notifications': { json: { data: [item], unread: 1 } },
                            'POST /api/notifications/read': { json: { data: [{ ...item, read_at: '2026-01-15T19:30:00+00:00' }], unread: 0 } },
                        }),
                    ),
                );
                await page.goto('/');
                await expect(page.getByTestId('top-row').first()).toBeVisible();
                await page.getByRole('button', { name: 'Notifications' }).click();
                const list = page.getByRole('dialog', { name: 'Notifications' });
                await expect(list.getByTestId('notification')).toHaveCount(1);
                const note = list.getByText(text, { exact: true });
                await expect(note).toHaveText(text);
                await expectWraps(note, v, 'the notification text');
                await noOverflow(page, 'the notification list');
            });
        });
    }

    for (const v of VERSUS_VIEWPORTS) {
        test.describe(`versus ${size(v)}`, () => {
            test.use(viewport(v));
            const phone = v.width === 360 && v.height === 640;

            test('the match: the ScoreBug (and the side panel) fit, the page does not scroll, every cut name has its title', async ({ page }) => {
                await stubApi(page, signedInStubs(wideOverrides()));
                await page.goto('/play');
                await expectGameLoaded(page);
                await expect(page.getByTestId('player-name')).toHaveText(WIDE_NAME);
                if (v.width >= 1024) await expect(page.getByTestId('side-leaderboard-row')).toHaveCount(5);
                await noOverflow(page, 'the match');
                await noDocumentScroll(page, 'the match');
                const bug = await boxOf(page.getByTestId('player-name'), 'own name');
                expect(outside(bug, v.width, v.height), `own name ${describeBox(bug)} outside the viewport`).toEqual([]);
                expect(await cutNamesWithoutTitle(page), 'cut names without a title in the match').toEqual([]);
                if (phone) await expectCutWithTitle(page.getByTestId('player-name'), 'the own name');
            });

            test('a battle: both bugs fit apart, the page does not scroll, every cut name has its title', async ({ page }) => {
                await openBattle(page, wideBattle());
                await expect(page.getByTestId('opponent-name')).toHaveText(WIDE_NAME);
                await noOverflow(page, 'a battle');
                await noDocumentScroll(page, 'a battle');
                const mine = await boxOf(page.getByTestId('player-name'), 'own name');
                const theirs = await boxOf(page.getByTestId('opponent-bug'), 'opponent bug');
                expect(outside(mine, v.width, v.height), `own name ${describeBox(mine)} outside the viewport`).toEqual([]);
                expect(outside(theirs, v.width, v.height), `opponent bug ${describeBox(theirs)} outside the viewport`).toEqual([]);
                const apart = mine.x + mine.width <= theirs.x + 0.5 || theirs.x + theirs.width <= mine.x + 0.5 || mine.y + mine.height <= theirs.y + 0.5 || theirs.y + theirs.height <= mine.y + 0.5;
                expect(apart, `own name ${describeBox(mine)} and opponent bug ${describeBox(theirs)} overlap`).toBe(true);
                expect(await cutNamesWithoutTitle(page), 'cut names without a title in a battle').toEqual([]);
                if (phone) {
                    await expectCutWithTitle(page.getByTestId('player-name'), 'the own name');
                    await expectCutWithTitle(page.getByTestId('opponent-name'), "the opponent's name");
                }
            });

            test('the away notice: one line inside the viewport, the countdown shows, the name has its title', async ({ page }) => {
                await openBattle(page, wideBattle(true));
                const notice = page.getByTestId('versus-notice');
                await expect(notice).toContainText(`${WIDE_NAME} disconnected`);
                const name = notice.getByTestId('versus-notice-name');
                await expect(name).toHaveAttribute('title', WIDE_NAME);
                const box = await boxOf(notice, 'the notice');
                expect(outside(box, v.width, v.height), `notice ${describeBox(box)} outside the viewport`).toEqual([]);
                const time = await boxOf(notice.getByTestId('versus-notice-time'), 'the countdown');
                expect(outside(time, v.width, v.height), `countdown ${describeBox(time)} outside the viewport`).toEqual([]);
                expect(time.x + time.width, 'the countdown ends inside the notice').toBeLessThanOrEqual(box.x + box.width + 0.5);
                const nameBox = await boxOf(name, 'the name');
                expect(Math.abs(nameBox.y + nameBox.height / 2 - (time.y + time.height / 2)), 'the name and the countdown are on one line').toBeLessThanOrEqual(2);
                await noOverflow(page, 'a battle with a notice');
                await noDocumentScroll(page, 'a battle with a notice');
                expect(await cutNamesWithoutTitle(page), 'cut names without a title with the notice').toEqual([]);
                if (phone) await expectCutWithTitle(name, 'the name in the notice');
            });

            test('the result: the headline and the reason wrap, every cut name has its title', async ({ page }) => {
                await openBattleResult(page, wideOverrides(), (duel) => {
                    duel.me.name = WIDE_NAME;
                    duel.opponent.name = WIDE_NAME;
                    duel.result = { outcome: 'win', reason: 'forfeit', winner_id: BATTLE.me, forfeited_by: BATTLE.opponent };
                });
                const result = page.getByTestId('versus-result');
                await expect(result.getByTestId('versus-headline')).toHaveText(`${WIDE_NAME} wins.`);
                await expect(result.getByTestId('versus-reason')).toHaveText(`${WIDE_NAME} forfeited.`);
                await expectWraps(result.getByTestId('versus-headline'), v, 'the headline');
                await expectWraps(result.getByTestId('versus-reason'), v, 'the reason');
                await expect(result.getByTestId('versus-total-me')).toBeVisible();
                await expect(result.getByTestId('versus-total-opponent')).toBeVisible();
                await noOverflow(page, 'the result');
                expect(await cutNamesWithoutTitle(page), 'cut names without a title on the result').toEqual([]);
            });

            for (const [variant, role] of [
                ['incoming', 'opponent'],
                ['outgoing', 'challenger'],
            ] as const) {
                test(`the ${variant} invite banner on Home: inside the viewport, the countdown shows, the name has its title`, async ({ page }) => {
                    await stubApi(page, signedInStubs(wideOverrides({ 'GET /api/versus/current': wideInvite(role) })));
                    await page.goto('/');
                    const banner = page.getByTestId('invite-banner');
                    await expect(banner).toHaveAttribute('data-variant', variant);
                    const box = await boxOf(banner, 'banner');
                    expect(outside(box, v.width, v.height), `banner ${describeBox(box)} outside the viewport`).toEqual([]);
                    const clock = await boxOf(banner.getByTestId('invite-countdown'), 'countdown');
                    expect(clock.x + clock.width, 'the countdown ends inside the banner').toBeLessThanOrEqual(box.x + box.width + 0.5);
                    await noOverflow(page, `the ${variant} banner`);
                    expect(await cutNamesWithoutTitle(page), `cut names without a title with the ${variant} banner`).toEqual([]);
                });
            }

            test('the battle history: no overflow, every cut name has its title', async ({ page }) => {
                const row = { id: 31, opponent: { id: BATTLE.opponent, name: WIDE_NAME }, my_total: 154, opponent_total: 120, outcome: 'win', reason: 'completed', finished_at: '2026-11-28T14:24:20+00:00' };
                await stubApi(page, signedInStubs(wideOverrides({ 'GET /api/me/versus': { json: { data: [row], current_page: 1, last_page: 1, total: 1 } } })));
                await page.goto('/versus/history');
                await expect(page.getByTestId('versus-row')).toHaveCount(1);
                await expect(page.getByTestId('versus-row')).toContainText(WIDE_NAME);
                await noOverflow(page, '/versus/history');
                expect(await cutNamesWithoutTitle(page), 'cut names without a title on /versus/history').toEqual([]);
            });
        });
    }
});
