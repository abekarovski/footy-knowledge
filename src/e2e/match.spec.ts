import type { Locator, Page } from '@playwright/test';
import {
    currentRound,
    expect,
    fixture,
    GUEST,
    kickOff,
    login,
    logout,
    outOf,
    playLongestWord,
    quickfireQuestion,
    register,
    signedInStubs,
    status,
    stepGuess,
    stepPuzzle,
    stubApi,
    tab,
    test,
    type Stub,
} from './support';

// The match shell of issue #13 (stage 3): ScoreBug, round rail, stage, dock, Full Time. Runs in the chromium and mobile
// projects, both with reduced motion (no round intro, Full Time shows its end state at once). The match is at /play;
// register + kickOff get there from Home. Nothing here reads a board's own markup beyond what game.spec.ts reads; the
// stage 4 block checks that the stage holds only the board (status line and inputs are in the dock).

const ROUNDS = [
    { name: 'Longest Word', token: '--kit-longest-word' },
    { name: 'Connections', token: '--kit-connections' },
    { name: 'Quickfire', token: '--kit-quickfire' },
    { name: 'Step by Step', token: '--kit-steps' },
    { name: 'Associations', token: '--kit-associations' },
    { name: 'Full Time', token: '--c-floodlight' },
];

// The GAMES descriptions of stores/game.ts, which the Rules sheet shows.
const LONGEST_WORD_RULE = 'Stop the 12 letters, then make the longest footballer, club or football word you can in 60 seconds. 2 points a letter.';
const QUICKFIRE_RULE = 'Ten questions. Right is +10, wrong is −5, skipping is 0.';

const FINISH_NOW = 'Finish the game now? Anything you haven’t played scores nothing.';
const NEW_GAME = 'Start a new game? Your score will be cleared and new letters drawn.';

/** The colour a design token resolves to, as the browser computes it (rgb(...)). */
async function tokenColour(page: Page, token: string): Promise<string> {
    return page.evaluate((name) => {
        const probe = document.createElement('span');
        probe.style.color = `var(${name})`;
        document.body.append(probe);
        const colour = getComputedStyle(probe).color;
        probe.remove();
        return colour;
    }, token);
}

/** A pip's two colours that carry the kit colour: its ring (border) and its fill (background once the round is done). */
async function pipColours(pip: Locator): Promise<string[]> {
    return pip.evaluate((el) => {
        const style = getComputedStyle(el);
        return [style.borderTopColor, style.backgroundColor];
    });
}

function rail(page: Page, name: string): Locator {
    return page.getByRole('tab', { name, exact: true });
}

/** Full Time on an unfinished game: the confirm, then "Finish game". */
async function finishFromRail(page: Page): Promise<void> {
    await rail(page, 'Full Time').click();
    await expect(page.getByRole('dialog')).toContainText(FINISH_NOW);
    await page.getByRole('button', { name: 'Finish game' }).click();
    await expect(page.getByTestId('final-score')).toBeVisible();
}

test.describe('stage 3', () => {
    test('the ScoreBug shows the player name and the score on every tab, Full Time included', async ({ page }) => {
        const player = await register(page);
        await kickOff(page);

        for (const round of ROUNDS.slice(0, 5)) {
            await tab(page, round.name);
            await expect(page.getByTestId('player-name'), round.name).toContainText(player.name);
            await expect(page.getByTestId('score'), round.name).toHaveText(outOf(0, 194));
        }

        await finishFromRail(page);
        await expect(page.getByTestId('player-name')).toContainText(player.name);
        await expect(page.getByTestId('score')).toHaveText(outOf(0, 194));
    });

    test('the round rail is one tablist with exactly the six names', async ({ page }) => {
        await register(page);
        await kickOff(page);

        await expect(page.getByRole('tablist')).toHaveCount(1);
        await expect(page.getByRole('tab')).toHaveCount(6);
        for (const round of ROUNDS) await expect(rail(page, round.name), round.name).toHaveCount(1);
        await expect(rail(page, 'Longest Word')).toHaveAttribute('aria-selected', 'true');
    });

    test('the arrow keys move the focus along the rail and Enter selects (manual activation)', async ({ page }) => {
        await register(page);
        await kickOff(page);

        await rail(page, 'Longest Word').focus();
        await page.keyboard.press('ArrowRight');
        await expect(rail(page, 'Connections')).toBeFocused();
        await expect(rail(page, 'Longest Word')).toHaveAttribute('aria-selected', 'true');
        await expect(rail(page, 'Connections')).toHaveAttribute('aria-selected', 'false');

        await page.keyboard.press('Enter');
        await expect(rail(page, 'Connections')).toHaveAttribute('aria-selected', 'true');
        await expect(page.getByTestId('connections-title')).toBeVisible();
    });

    test('a pip is in its game kit colour; the score shows once the round is done', async ({ page }) => {
        await register(page);
        await kickOff(page);

        for (const round of ROUNDS) {
            const pip = rail(page, round.name).getByTestId('pip');
            await expect(pip, round.name).toHaveCount(1);
            expect(await pipColours(pip), `${round.name} pip colour`).toContain(await tokenColour(page, round.token));
            await expect(rail(page, round.name).getByTestId('pip-score'), `${round.name} score before it is done`).toHaveCount(0);
        }

        const points = await playLongestWord(page);
        await expect(rail(page, 'Longest Word').getByTestId('pip-score')).toHaveText(String(points));
        await expect(rail(page, 'Connections').getByTestId('pip-score')).toHaveCount(0);
        // Done or not, the pip keeps the kit colour.
        expect(await pipColours(rail(page, 'Longest Word').getByTestId('pip'))).toContain(await tokenColour(page, '--kit-longest-word'));
    });

    test('the dock holds the status line in a polite live region, and the stage does not', async ({ page }) => {
        await register(page);
        await kickOff(page);

        const dock = page.getByTestId('dock');
        await expect(dock).toBeVisible();
        await expect(page.getByTestId('status-head')).toHaveCount(1);
        await expect(dock.getByTestId('status-head')).toHaveCount(1);
        await expect(page.getByTestId('stage').getByTestId('status-head')).toHaveCount(0);
        await expect(status(page)).toHaveText('Pick the letters');
        expect(await status(page).evaluate((el) => !!el.closest('[aria-live="polite"]'))).toBe(true);

        // The same on the other rounds: still one status line, still in the dock.
        await tab(page, 'Quickfire');
        await expect(page.getByTestId('status-head')).toHaveCount(1);
        await expect(dock.getByTestId('status-head')).toHaveCount(1);
    });

    test('there is no round intro under reduced motion', async ({ page }) => {
        await register(page);
        await kickOff(page);
        await expect(page.getByTestId('board')).toBeVisible();
        await expect(page.getByTestId('round-intro')).toHaveCount(0);
        await tab(page, 'Connections');
        await expect(page.getByTestId('connections-title')).toBeVisible();
        await expect(page.getByTestId('round-intro')).toHaveCount(0);
    });

    test('every finished round puts its result plate and "Next: …" in the dock, and Full Time follows', async ({ page }) => {
        test.setTimeout(240_000);
        await register(page);
        await kickOff(page);
        const dock = page.getByTestId('dock');
        const stage = page.getByTestId('stage');

        // Longest Word: the real best word.
        const longest = await playLongestWord(page);
        await expect(dock.getByTestId('status-head')).toHaveText(`+${longest} points`);
        await expect(dock.getByRole('button', { name: 'Next: Connections' })).toBeVisible();
        await expect(stage.getByRole('button', { name: /^Next: / })).toHaveCount(0);
        await dock.getByRole('button', { name: 'Next: Connections' }).click();
        await expect(rail(page, 'Connections')).toHaveAttribute('aria-selected', 'true');

        // Connections: finish with nothing linked.
        await page.getByRole('button', { name: 'Finish' }).click();
        await page.getByRole('dialog').getByRole('button', { name: 'Finish' }).click();
        await expect(dock.getByTestId('status-head')).toHaveText('+0 points');
        await expect(page.getByText('0 of 10 linked.')).toBeVisible();
        await dock.getByRole('button', { name: 'Next: Quickfire' }).click();
        await expect(rail(page, 'Quickfire')).toHaveAttribute('aria-selected', 'true');

        // Quickfire: skip all ten.
        for (let i = 0; i < 10; i++) {
            await expect(page.getByTestId('question').getByTestId('question-number')).toHaveText(`Question ${i + 1} of 10`, { timeout: 15_000 });
            const q = await quickfireQuestion(page);
            await page.getByRole('button', { name: 'Skip' }).click();
            await expect(page.getByText(`The answer is ${q.options[q.answer]}.`)).toBeVisible();
        }
        await expect(dock.getByTestId('status-head')).toHaveText('0 points', { timeout: 15_000 });
        await dock.getByRole('button', { name: 'Next: Step by Step' }).click();
        await expect(rail(page, 'Step by Step')).toHaveAttribute('aria-selected', 'true');

        // Step by Step: right on step 1.
        const puzzle = await stepPuzzle(page);
        await page.getByLabel('Your guess').fill(stepGuess(puzzle));
        await page.getByRole('button', { name: 'Guess' }).click();
        await expect(dock.getByTestId('status-head')).toHaveText('+20 points');
        await dock.getByRole('button', { name: 'Next: Associations' }).click();
        await expect(rail(page, 'Associations')).toHaveAttribute('aria-selected', 'true');

        // Associations: give up.
        await page.getByRole('button', { name: 'Give up and reveal the answers' }).click();
        await expect(page.getByRole('dialog')).toContainText('Reveal every answer in this round?');
        await page.getByRole('button', { name: 'Reveal answers' }).click();
        await expect(dock.getByTestId('status-head')).toHaveText('Revealed, 0 points');
        await expect(dock.getByRole('button', { name: 'See your result' })).toBeVisible();
        await dock.getByRole('button', { name: 'See your result' }).click();

        // Every round is done: Full Time opens without the confirm. Under reduced motion it is final at once.
        const total = longest + 20;
        const finalScore = page.getByTestId('final-score');
        await finalScore.waitFor({ timeout: 10_000 });
        expect(await finalScore.textContent(), 'final-score on its first frame').toMatch(outOf(total, 194));
        expect(await page.getByRole('button', { name: 'Play again with new letters' }).isEnabled(), 'Play again on the first frame').toBe(true);
        await expect(page.getByRole('dialog')).toHaveCount(0);
        await expect(page.getByRole('heading', { name: /your final score$/ })).toBeVisible();
        await expect(page.getByTestId('score')).toHaveText(outOf(total, 194));

        // The same data for assistive tech: Game / Points / Max and a Total row.
        const table = page.getByRole('table');
        await expect(table).toHaveCount(1);
        const rows = table.getByRole('row');
        await expect(rows).toHaveCount(7);
        await expect(rows.nth(0).locator('th, td')).toHaveText(['Game', 'Points', 'Max']);
        await expect(rows.nth(1).locator('th, td')).toHaveText(['Longest Word', String(longest), '24']);
        await expect(rows.nth(2).locator('th, td')).toHaveText(['Connections', '0', '20']);
        await expect(rows.nth(3).locator('th, td')).toHaveText(['Quickfire', '0', '100']);
        await expect(rows.nth(4).locator('th, td')).toHaveText(['Step by Step', '20', '20']);
        await expect(rows.nth(5).locator('th, td')).toHaveText(['Associations', '0', '30']);
        await expect(rows.nth(6).locator('th, td')).toHaveText(['Total', String(total), '194']);
    });

    test('Full Time on an unfinished game asks first; Cancel stays, Finish game finishes; the banner says so', async ({ page }) => {
        await register(page);
        await kickOff(page);
        await tab(page, 'Step by Step');
        await page.getByRole('button', { name: 'Next step' }).click();

        await rail(page, 'Full Time').click();
        await expect(page.getByRole('dialog')).toContainText(FINISH_NOW);
        await page.getByRole('button', { name: 'Cancel' }).click();
        await expect(page.getByRole('dialog')).toHaveCount(0);
        await expect(rail(page, 'Step by Step')).toHaveAttribute('aria-selected', 'true');
        await expect(page.getByTestId('final-score')).toHaveCount(0);

        await rail(page, 'Full Time').click();
        await page.getByRole('button', { name: 'Finish game' }).click();
        const finalScore = page.getByTestId('final-score');
        await finalScore.waitFor({ timeout: 10_000 });
        expect(await finalScore.textContent(), 'final-score on its first frame').toMatch(outOf(0, 194));
        await expect(page.getByRole('button', { name: 'Play again with new letters' })).toBeEnabled();

        // A finished game is read only: the rounds show the banner.
        await tab(page, 'Step by Step');
        await expect(page.getByText('This game is finished. Use New game to play again.')).toBeVisible();
    });

    test('New game asks first; Cancel keeps the game, Start over deals a new one', async ({ page }) => {
        await register(page);
        await kickOff(page);
        const points = await playLongestWord(page);
        await expect(page.getByTestId('score')).toHaveText(outOf(points, 194));

        await page.getByRole('button', { name: 'New game' }).click();
        await expect(page.getByRole('dialog')).toContainText(NEW_GAME);
        await page.getByRole('button', { name: 'Cancel' }).click();
        await expect(page.getByRole('dialog')).toHaveCount(0);
        await expect(page.getByTestId('score')).toHaveText(outOf(points, 194));
        await expect(status(page)).toHaveText(`+${points} points`);

        await page.getByRole('button', { name: 'New game' }).click();
        await page.getByRole('button', { name: 'Start over' }).click();
        await expect(rail(page, 'Longest Word')).toHaveAttribute('aria-selected', 'true');
        await expect(status(page)).toHaveText('Pick the letters');
        await expect(page.getByTestId('score')).toHaveText(outOf(0, 194));
        await expect(rail(page, 'Longest Word').getByTestId('pip-score')).toHaveCount(0);
    });

    test.describe('on a phone-sized screen', () => {
        test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

        test('Home goes back to Home and Continue match comes back to the same round', async ({ page }) => {
            await register(page);
            await kickOff(page);
            await tab(page, 'Connections');

            await expect(page.getByRole('link', { name: 'Home', exact: true })).toBeVisible();
            await page.getByRole('link', { name: 'Home', exact: true }).click();
            await expect(page).toHaveURL(/\/$/);
            await expect(page.getByRole('link', { name: 'Continue match' })).toBeVisible();

            await page.getByRole('link', { name: 'Continue match' }).click();
            await expect(page).toHaveURL(/\/play$/);
            await expect(rail(page, 'Connections')).toHaveAttribute('aria-selected', 'true');
        });

        test('Rules opens the description of the current round; it is not above the board', async ({ page }) => {
            await register(page);
            await kickOff(page);

            // After the intro the rule is behind the button, not on the page.
            await expect(page.getByText(LONGEST_WORD_RULE).first()).toBeHidden();
            await expect(page.getByTestId('stage').getByText(LONGEST_WORD_RULE)).toHaveCount(0);

            await page.getByRole('button', { name: 'Rules' }).click();
            const dialog = page.getByRole('dialog');
            await expect(dialog).toContainText(LONGEST_WORD_RULE);
            await page.keyboard.press('Escape');
            await expect(dialog).toHaveCount(0);

            await tab(page, 'Quickfire');
            await expect(page.getByText(QUICKFIRE_RULE).first()).toBeHidden();
            await page.getByRole('button', { name: 'Rules' }).click();
            await expect(page.getByRole('dialog')).toContainText(QUICKFIRE_RULE);
        });
    });

    test.describe('loading and failing', () => {
        test.describe('a slow load', () => {
            test('shows the skeleton, never the old "Loading…" text, then the match', async ({ page }) => {
                const slow: Stub = { json: fixture('current-game.json'), delay: 1200 };
                await stubApi(page, signedInStubs({ 'GET /api/games/current': slow }));
                await page.goto('/play');
                await expect(page.getByTestId('loading')).toBeVisible();
                // While it shows, no "Loading…" text is on the page.
                expect(await page.getByText(/Loading/).count(), 'text containing "Loading"').toBe(0);
                await expect(page.getByTestId('status-head')).toBeVisible();
                await expect(page.getByTestId('loading')).toHaveCount(0);
            });
        });

        test.describe('a failed load', () => {
            test.use({ allowProblems: [{ method: 'GET', path: '/api/games/current', status: 500 }] });

            test('shows the retry screen, and Try again loads the match', async ({ page }) => {
                let failing = true;
                await stubApi(
                    page,
                    signedInStubs({
                        'GET /api/games/current': () => (failing ? { status: 500, json: { message: 'Server Error' } } : { json: fixture('current-game.json') }),
                    }),
                );
                await page.goto('/play');
                await expect(page.getByText('Something went wrong')).toBeVisible();
                await expect(page.getByTestId('loading')).toHaveCount(0);

                failing = false;
                await page.getByRole('button', { name: 'Try again' }).click();
                await expect(page.getByTestId('status-head')).toBeVisible();
                await expect(page.getByText('Something went wrong')).toHaveCount(0);
            });
        });

        test('a guest on /play is sent to the login page', async ({ page }) => {
            await stubApi(page, { 'GET /api/auth/me': GUEST });
            await page.goto('/play');
            await expect(page).toHaveURL(/\/login/);
        });
    });
});

test.describe('stage 4', () => {
    test('the dock shows on every round and not on Full Time, which has nothing in it', async ({ page }) => {
        await register(page);
        await kickOff(page);
        const dock = page.getByTestId('dock');

        for (const round of ROUNDS.slice(0, 5)) {
            await tab(page, round.name);
            await expect(dock, round.name).toBeVisible();
        }

        await finishFromRail(page);
        await expect(dock, 'Full Time').toBeHidden();

        // Back on a round of the finished game, the dock is there again (with the round's result).
        await tab(page, 'Quickfire');
        await expect(dock, 'Quickfire after Full Time').toBeVisible();
        await expect(dock.getByTestId('status-head')).toHaveCount(1);
    });

    test('the stage contains only the board: no status line and no text input inside it', async ({ page }) => {
        await register(page);
        await kickOff(page);
        const stage = page.getByTestId('stage');
        const dock = page.getByTestId('dock');

        // Longest Word: the word input is in the dock.
        await page.getByRole('button', { name: 'Stop' }).click();
        await expect(status(page)).toHaveText('Make your word');
        await expect(stage.getByTestId('board')).toHaveCount(1);
        await expect(stage.getByTestId('status-head')).toHaveCount(0);
        await expect(stage.getByRole('textbox')).toHaveCount(0);
        await expect(dock.getByLabel('Your word')).toBeVisible();

        // Step by Step: the guess input is in the dock.
        await tab(page, 'Step by Step');
        await expect(stage.getByRole('textbox')).toHaveCount(0);
        await expect(stage.getByTestId('status-head')).toHaveCount(0);
        await expect(dock.getByLabel('Your guess')).toBeVisible();

        // Associations: picking a column puts its input in the dock.
        await tab(page, 'Associations');
        await page.getByRole('button', { name: 'Guess column A' }).click();
        await expect(stage.getByRole('textbox')).toHaveCount(0);
        await expect(dock.getByLabel('Column A', { exact: true })).toBeVisible();
    });
});

// The selected round is kept in localStorage (footy-tab). Full Time is only ever opened by finishing the game, so a
// stored Full Time must never show a game in progress: its "Play again with new letters" would end that game unasked.
test.describe('the stored round', () => {
    test('a stored Full Time opens a game in progress on its first round', async ({ page }) => {
        await register(page);
        await kickOff(page);
        await page.evaluate(() => localStorage.setItem('footy-tab', 'end'));

        await page.reload();
        await expect(currentRound(page, 'Longest Word')).toBeVisible();
        await expect(page.getByTestId('final-score')).toHaveCount(0);
        await expect(page.getByRole('heading', { name: /final score/ })).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Play again with new letters' })).toHaveCount(0);
        expect(await page.evaluate(() => localStorage.getItem('footy-tab'))).toBe('longest_word');
    });

    test('logging out forgets the round, so the next account does not open on Full Time', async ({ page }) => {
        // B has a game in progress.
        const b = await register(page);
        await kickOff(page);
        await logout(page);

        // A finishes a game and stays on Full Time, then logs out.
        await register(page);
        await kickOff(page);
        await rail(page, 'Full Time').click();
        await page.getByRole('button', { name: 'Finish game' }).click();
        await expect(page.getByTestId('final-score')).toBeVisible();
        expect(await page.evaluate(() => localStorage.getItem('footy-tab'))).toBe('end');
        await logout(page);
        expect(await page.evaluate(() => localStorage.getItem('footy-tab')), 'footy-tab after logout').toBeNull();

        // B logs in and opens the game in progress: the first round, not Full Time.
        await login(page, b);
        await expect(page).toHaveURL(/\/$/);
        await page.goto('/play');
        await expect(currentRound(page, 'Longest Word')).toBeVisible();
        await expect(page.getByTestId('final-score')).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Play again with new letters' })).toHaveCount(0);
    });
});
