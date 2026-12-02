import type { Page } from '@playwright/test';
import { expect, fixture, friendsBadge, friendsLink, signedInStubs, stubApi, tab, test } from './support';

// The app shell of issue #13 stage 2 (layouts/AppShell.vue, App.vue, ConfirmDialog.vue, the toast of a refused move).
// The API is stubbed with the fixtures in src/e2e/fixtures; the nav's own layout per viewport is also in layout.spec.ts.

const NEW_GAME_QUESTION = 'Start a new game? Your score will be cleared and new letters drawn.';

/** The match page with the "New game" confirm opened (the match shell's button). */
async function openConfirmOnMatch(page: Page) {
    await stubApi(page, signedInStubs());
    await page.goto('/play');
    await page.getByRole('button', { name: 'New game' }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toContainText(NEW_GAME_QUESTION);
    return dialog;
}

test.describe('the nav', () => {
    test('has Home, Games, Leaderboard, My games, Friends and Account, and marks the page you are on', async ({ page }) => {
        await stubApi(page, signedInStubs());
        await page.goto('/leaderboard');

        const nav = page.getByTestId('app-nav');
        await expect(page.getByRole('navigation', { name: 'Main' })).toHaveCount(1);
        await expect(nav).toBeVisible();
        await expect(nav.getByRole('link')).toHaveText(['Home', 'Games', 'Leaderboard', 'My games', 'Friends', 'Account']);
        await expect(nav.getByRole('link', { name: 'Home' })).toHaveAttribute('href', '/');
        await expect(nav.getByRole('link', { name: 'Leaderboard' })).toHaveAttribute('href', '/leaderboard');
        await expect(nav.getByRole('link', { name: 'My games' })).toHaveAttribute('href', '/history');
        await expect(nav.getByRole('link', { name: 'Account' })).toHaveAttribute('href', '/account');
        await expect(nav.getByRole('link', { name: 'Friends', exact: true })).toHaveAttribute('href', '/friends');
        await expect(nav.getByRole('link', { name: 'Leaderboard' })).toHaveAttribute('aria-current', 'page');
        await expect(nav.getByRole('link', { name: 'Home' })).not.toHaveAttribute('aria-current', 'page');

        await nav.getByRole('link', { name: 'My games' }).click();
        await expect(page).toHaveURL(/\/history$/);
        await expect(nav.getByRole('link', { name: 'My games' })).toHaveAttribute('aria-current', 'page');
    });

    test('Account opens the Account page and is marked current', async ({ page }) => {
        await stubApi(page, signedInStubs());
        await page.goto('/leaderboard');

        const account = page.getByTestId('app-nav').getByRole('link', { name: 'Account' });
        await account.click();
        await expect(page).toHaveURL(/\/account$/);
        await expect(account).toHaveAttribute('aria-current', 'page');
        await expect(page.getByRole('heading', { name: 'Account', level: 1 })).toBeVisible();
        await expect(page.getByTestId('account-name')).toHaveText('Sam Keeper');
        await expect(page.getByRole('button', { name: 'Log out', exact: true })).toBeVisible();
        await expect(page.getByRole('dialog')).toHaveCount(0);
    });

    test('Friends opens the Friends page and is marked current', async ({ page }) => {
        const unexpected = await stubApi(page, signedInStubs());
        await page.goto('/leaderboard');

        await friendsLink(page).click();
        await expect(page).toHaveURL(/\/friends$/);
        await expect(friendsLink(page)).toHaveAttribute('aria-current', 'page');
        await expect(page.getByRole('heading', { name: 'Friends', level: 1 })).toBeVisible();
        await expect(page.getByRole('tab', { name: 'Friends', exact: true })).toHaveAttribute('aria-selected', 'true');
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('Log out ends the session and goes to the login page', async ({ page }) => {
        const unexpected = await stubApi(page, signedInStubs({ 'POST /api/auth/logout': {} }));
        await page.goto('/account');

        const loggedOut = page.waitForRequest((r) => r.method() === 'POST' && new URL(r.url()).pathname === '/api/auth/logout');
        await page.getByRole('button', { name: 'Log out', exact: true }).click();
        await loggedOut;
        await expect(page).toHaveURL(/\/login/);
        await expect(page.getByRole('dialog')).toHaveCount(0);
        expect(unexpected, 'API calls the test did not stub').toEqual([]);
    });

    test('no page has a <details> element', async ({ page }) => {
        await stubApi(page, signedInStubs());
        for (const path of ['/leaderboard', '/history', '/play']) {
            await page.goto(path);
            await expect(page.getByTestId('loading')).toHaveCount(0);
            await expect(page.locator('details'), `${path} has a <details>`).toHaveCount(0);
        }
    });

    test.describe('on a phone (390x844)', () => {
        test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

        test('the bottom bar sits on the bottom edge on My games and is not there on the match', async ({ page }) => {
            await stubApi(page, signedInStubs());
            await page.goto('/history');
            const nav = page.getByTestId('app-nav');
            await expect(nav).toBeVisible();
            const box = (await nav.boundingBox())!;
            expect(box.y + box.height).toBeGreaterThanOrEqual(843);
            expect(box.y + box.height).toBeLessThanOrEqual(845);
            expect(box.height).toBeGreaterThanOrEqual(48);

            await page.goto('/play');
            await expect(page.getByRole('tab', { name: 'Longest Word' })).toBeVisible();
            await expect(page.getByTestId('app-nav')).toBeHidden();
        });
    });

    test.describe('on a desktop (1280x800)', () => {
        test.use({ viewport: { width: 1280, height: 800 }, hasTouch: false });

        test('the nav is a left rail, on the match too', async ({ page }) => {
            await stubApi(page, signedInStubs());
            for (const path of ['/leaderboard', '/play']) {
                await page.goto(path);
                const nav = page.getByTestId('app-nav');
                await expect(nav, path).toBeVisible();
                const box = (await nav.boundingBox())!;
                expect(box.x, `${path}: left edge`).toBeLessThanOrEqual(1);
                expect(box.height, `${path}: a rail is taller than wide`).toBeGreaterThan(box.width);
            }
        });
    });
});

test.describe('the nav order', () => {
    for (const v of [
        { width: 390, height: 844, where: 'the bottom bar' },
        { width: 1280, height: 800, where: 'the rail' },
    ]) {
        test.describe(`${v.width}x${v.height}`, () => {
            test.use({ viewport: { width: v.width, height: v.height }, hasTouch: v.width < 768 });

            test(`${v.where}: Friends with its badge comes before Account, and Account is last`, async ({ page }) => {
                const unexpected = await stubApi(page, signedInStubs({ 'GET /api/friends/requests/count': { json: { incoming: 3 } } }));
                await page.goto('/leaderboard');

                const nav = page.getByTestId('app-nav');
                await expect(nav).toBeVisible();
                await expect(friendsBadge(page)).toHaveText('3');
                const links = nav.getByRole('link');
                const names = ['Home', 'Games', 'Leaderboard', 'My games', 'Friends, 3 pending requests', 'Account'];
                await expect(links).toHaveCount(names.length);
                for (const [i, name] of names.entries()) {
                    await expect(links.nth(i), `link ${i + 1}`).toHaveAccessibleName(name);
                }
                await expect(links.last()).toHaveAttribute('href', '/account');
                expect(unexpected, 'API calls the test did not stub').toEqual([]);
            });
        });
    }
});

test.describe('the Friends badge', () => {
    for (const v of [
        { width: 390, height: 844, where: 'the bottom bar' },
        { width: 1280, height: 800, where: 'the rail' },
    ]) {
        test.describe(`${v.width}x${v.height}`, () => {
            test.use({ viewport: { width: v.width, height: v.height }, hasTouch: v.width < 768 });

            test(`3 incoming requests: "3" on the Friends link in ${v.where}, in its accessible name too`, async ({ page }) => {
                const unexpected = await stubApi(page, signedInStubs({ 'GET /api/friends/requests/count': { json: { incoming: 3 } } }));
                await page.goto('/leaderboard');

                await expect(friendsBadge(page)).toHaveText('3');
                await expect(friendsBadge(page)).toBeVisible();
                await expect(friendsLink(page)).toHaveAccessibleName('Friends, 3 pending requests');
                // The badge sits inside the link.
                const link = (await friendsLink(page).boundingBox())!;
                const badge = (await friendsBadge(page).boundingBox())!;
                expect(badge.x).toBeGreaterThanOrEqual(link.x);
                expect(badge.x + badge.width).toBeLessThanOrEqual(link.x + link.width);
                expect(badge.y).toBeGreaterThanOrEqual(link.y);
                expect(unexpected, 'API calls the test did not stub').toEqual([]);
            });
        });
    }

    test('1 incoming request: the singular in the accessible name', async ({ page }) => {
        await stubApi(page, signedInStubs({ 'GET /api/friends/requests/count': { json: { incoming: 1 } } }));
        await page.goto('/');
        await expect(friendsBadge(page)).toHaveText('1');
        await expect(friendsLink(page)).toHaveAccessibleName('Friends, 1 pending request');
    });

    test('no incoming request: no badge, the link is named "Friends"', async ({ page }) => {
        let counted = false;
        await stubApi(
            page,
            signedInStubs({
                'GET /api/friends/requests/count': () => {
                    counted = true;
                    return { json: { incoming: 0 } };
                },
            }),
        );
        await page.goto('/leaderboard');
        await expect(page.getByTestId('leaderboard-row').first()).toBeVisible();
        await expect.poll(() => counted, 'the shell read the count').toBe(true);
        await expect(friendsBadge(page)).toHaveCount(0);
        await expect(friendsLink(page)).toHaveAccessibleName('Friends');
    });

    test('the count is read on load and on the channel join, not on every page change', async ({ page }) => {
        let reads = 0;
        await stubApi(
            page,
            signedInStubs({
                'GET /api/friends/requests/count': () => {
                    reads++;
                    return { json: { incoming: 2 } };
                },
            }),
        );
        await page.goto('/');
        await expect(friendsBadge(page)).toHaveText('2');
        // Read on mount and on the first join of the channel (the fake socket); nothing in flight when /friends opens.
        await expect.poll(() => reads, 'GET /api/friends/requests/count on mount and on the first join').toBe(2);
        await page.getByTestId('app-nav').getByRole('link', { name: 'Leaderboard' }).click();
        await expect(page.getByTestId('leaderboard-row').first()).toBeVisible();
        await friendsLink(page).click();
        await expect(page.getByRole('tab', { name: 'Requests', exact: true })).toBeVisible();
        // Opening /friends sets the badge from the Incoming list it loads (fixtures/friend-requests.json: one request).
        await expect(friendsBadge(page)).toHaveText('1');
        expect(reads).toBe(2);
    });

    test.describe('a failed count read', () => {
        test.use({ allowProblems: [{ method: 'GET', path: '/api/friends/requests/count', status: 500 }] });

        test('shows no badge and no error on the page', async ({ page }) => {
            await stubApi(page, signedInStubs({ 'GET /api/friends/requests/count': { status: 500, json: { message: 'Server Error' } } }));
            await page.goto('/leaderboard');
            await expect(page.getByTestId('leaderboard-row').first()).toBeVisible();
            await expect(friendsBadge(page)).toHaveCount(0);
            await expect(page.getByText('Something went wrong')).toHaveCount(0);
            await expect(page.getByRole('status').getByRole('img', { name: 'Error' })).toHaveCount(0);
        });
    });
});

test.describe('the confirm dialog', () => {
    test('is a dialog with the question and its buttons; Cancel closes it, Escape too', async ({ page }) => {
        const dialog = await openConfirmOnMatch(page);
        await expect(dialog).toHaveAttribute('aria-modal', 'true');
        await expect(dialog.getByRole('button', { name: 'Start over' })).toBeVisible();
        await dialog.getByRole('button', { name: 'Cancel' }).click();
        await expect(page.getByRole('dialog')).toHaveCount(0);

        await page.getByRole('button', { name: 'New game' }).click();
        await expect(page.getByRole('dialog')).toContainText(NEW_GAME_QUESTION);
        await page.keyboard.press('Escape');
        await expect(page.getByRole('dialog')).toHaveCount(0);
    });

    test.describe('on a phone (390x844)', () => {
        test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

        test('is a bottom sheet', async ({ page }) => {
            const dialog = await openConfirmOnMatch(page);
            await expect
                .poll(async () => {
                    const box = (await dialog.boundingBox())!;
                    return [Math.round(box.x), Math.round(box.width), Math.round(box.y + box.height)];
                })
                .toEqual([0, 390, 844]);
        });
    });

    test.describe('on a desktop (1280x800)', () => {
        test.use({ viewport: { width: 1280, height: 800 }, hasTouch: false });

        test('is a centred dialog', async ({ page }) => {
            const dialog = await openConfirmOnMatch(page);
            await expect
                .poll(async () => {
                    const box = (await dialog.boundingBox())!;
                    return [Math.abs(box.x + box.width / 2 - 640) <= 2, Math.abs(box.y + box.height / 2 - 400) <= 4, box.y + box.height < 800];
                })
                .toEqual([true, true, true]);
        });
    });
});

test.describe('a refused move', () => {
    test('a 409 shows its message as a toast, not only in the status line', async ({ page }) => {
        const game = fixture<{ id: number }>('current-game.json');
        const message = 'This round is already finished.';
        await stubApi(
            page,
            signedInStubs({
                [`POST /api/games/${game.id}/connections/match`]: { status: 409, json: { message } },
                [`GET /api/games/${game.id}`]: { json: game },
            }),
        );
        await page.goto('/play');
        await tab(page, 'Connections');
        await page.getByTestId('connections-left').getByRole('button').first().click();
        await page.getByTestId('connections-right').getByRole('button').first().click();

        const toast = page.getByRole('status').filter({ hasText: message });
        await expect(toast).toBeVisible();
    });

    test('a 422 shows its message as a toast', async ({ page }) => {
        const game = fixture<{ id: number }>('current-game.json');
        const message = 'That item is not on the board.';
        await stubApi(
            page,
            signedInStubs({
                [`POST /api/games/${game.id}/connections/match`]: { status: 422, json: { message, errors: { left_id: [message] } } },
            }),
        );
        await page.goto('/play');
        await tab(page, 'Connections');
        await page.getByTestId('connections-left').getByRole('button').first().click();
        await page.getByTestId('connections-right').getByRole('button').first().click();

        await expect(page.getByRole('status').filter({ hasText: message })).toBeVisible();
    });
});
