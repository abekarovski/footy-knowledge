import type { Page } from '@playwright/test';
import {
    associationsPuzzle,
    bestWord,
    boardLetters,
    duelState,
    expect,
    expectComputerWord,
    expectHomeWithoutGame,
    finishPlay,
    guessAssociation,
    kickOff,
    login,
    logout,
    outOf,
    playConnections,
    playQuickfire,
    playSteps,
    register,
    registerOnline,
    startBattle,
    status,
    stepGuess,
    stepPuzzle,
    tab,
    test,
    versusResult,
    type Contender,
} from './support';

// The smoke set, on the real stack: register and log in, a full match to Full Time, a versus battle between two
// players.
//
// Playwright is not part of issue work: `footy-work-issue`, `footy-resume-issue`, `footy-qa-issue` and their agents
// write no browser spec and no screenshot baseline and run no Playwright spec (owner decision 2026-12-05, #103).
// `src/e2e` holds only the smoke set (`smoke.spec.ts`), the bundle budget checks (`budget.spec.ts`) and the build tools
// (`tools/`). The smoke set and the budget checks run only in the production gate (`full-suite.sh`); the tools are not
// part of it and are run by hand.

/** Longest Word with the extra checks of the perfect game: the board shows both words. */
async function playLongestWord(page: Page): Promise<number> {
    const letters = await boardLetters(page);
    const word = bestWord(letters);
    expect(word.length).toBeGreaterThanOrEqual(7);
    await page.getByLabel('Your word').fill(word);
    await page.getByRole('button', { name: 'Lock', exact: true }).click();

    await expect(status(page)).toHaveText(`+${word.length * 2} points`);
    await expect(page.getByTestId('your-word')).toHaveText(word);
    await expectComputerWord(page, letters);
    return word.length * 2;
}

/** The first player of a battle: the test's own page. */
async function firstPlayer(page: Page): Promise<Contender> {
    return { page, ...(await registerOnline(page)) };
}

/** Opens Step by Step and guesses its answer on the first step: 20 points. */
async function scoreSteps(page: Page): Promise<number> {
    await tab(page, 'Step by Step');
    return playSteps(page);
}

test('a new player registers, logs out and logs in again', async ({ page }) => {
    const player = await register(page);
    await expect(page.getByRole('link', { name: 'Continue match' })).toHaveCount(0);

    await logout(page);
    await login(page, player);

    await expectHomeWithoutGame(page);
    await expect(page.getByRole('link', { name: 'Continue match' })).toHaveCount(0);
});

test('a full match: every round scored, Full Time, the leaderboard and Stats', async ({ page }) => {
    test.setTimeout(180_000);
    const player = await register(page);
    await kickOff(page);

    const longest = await playLongestWord(page);

    await page.getByRole('button', { name: 'Next: Connections' }).click();
    const connections = await playConnections(page);
    await expect(status(page)).toHaveText('+16 points');
    await expect(page.getByText('8 of 8 linked.')).toBeVisible();

    await page.getByRole('button', { name: 'Next: Quickfire' }).click();
    await playQuickfire(page, (q) => q.answer);
    await expect(status(page)).toHaveText('100 points', { timeout: 15_000 });
    await expect(page.getByText('10 of 10 right.')).toBeVisible();

    await page.getByRole('button', { name: 'Next: Step by Step' }).click();
    const steps = await stepPuzzle(page);
    await page.getByLabel('Your guess').fill(stepGuess(steps));
    await page.getByRole('button', { name: 'Guess' }).click();
    await expect(status(page)).toHaveText('+20 points');
    await expect(page.getByTestId('steps-answer')).toHaveText(steps.answer);

    await page.getByRole('button', { name: 'Next: Associations' }).click();
    const assoc = await associationsPuzzle(page);
    await guessAssociation(page, 'A', assoc.columns[0].typed);
    await expect(page.getByRole('button', { name: 'Guess column A' })).toHaveCount(0);
    await expect(page.locator('.assoc-solution[data-state="right"]')).toHaveCount(1);
    await guessAssociation(page, 'F', assoc.final);
    await expect(status(page)).toHaveText('Solved, 30 points');

    const total = longest + connections + 100 + 20 + 30;
    await page.getByRole('button', { name: 'See your result' }).click();
    await expect(page.getByTestId('final-score')).toHaveText(outOf(total, 190));
    await expect(page.getByTestId('score')).toHaveText(outOf(total, 190));

    await page.goto('/leaderboard');
    const row = page.getByTestId('leaderboard-row').filter({ hasText: player.name });
    await expect(row).toHaveCount(1);
    await expect(row.getByTestId('leaderboard-score')).toHaveText(outOf(total, 190));
    // The caller's own row is marked, nobody else's is.
    await expect(row.getByTestId('you-chip')).toHaveText('You');
    await expect(page.getByTestId('you-chip')).toHaveCount(1);

    await page.goto('/stats');
    await expect(page.getByTestId('game-card')).toHaveCount(1);
    await expect(page.getByTestId('game-card').getByTestId('game-score')).toHaveText(outOf(total, 190));
});

test('a versus battle between two players: challenge, accept, both finish, the result on both pages', async ({ page, newPlayerPage }) => {
    const a = await firstPlayer(page);
    const b = await newPlayerPage();
    const duelId = await startBattle(a, b);
    const points = await scoreSteps(a.page);

    // A reaches Full Time first and waits; B finishing ends the battle at once.
    await finishPlay(a.page);
    await expect(versusResult(a.page)).toContainText(`Waiting for ${b.player.name}`);
    await expect(versusResult(a.page).getByTestId('versus-headline')).toHaveCount(0);
    await finishPlay(b.page);

    for (const p of [a, b]) {
        const result = versusResult(p.page);
        await expect(result.getByTestId('versus-headline')).toHaveText(`${a.player.name} wins.`);
        // Nobody forfeited or disconnected: no reason line.
        await expect(result.getByTestId('versus-reason')).toHaveCount(0);
        await expect(result.getByTestId('versus-rematch')).toBeVisible();
        for (const round of ['longest_word', 'connections', 'quickfire', 'steps', 'associations']) {
            await expect(result.getByTestId(`versus-round-${round}`)).toBeVisible();
        }
    }
    const mine = versusResult(a.page);
    await expect(mine.getByTestId('versus-total-me')).toContainText(String(points));
    await expect(mine.getByTestId('versus-total-opponent')).toContainText('0');
    await expect(mine.getByTestId('versus-round-steps').locator('[data-side="me"]')).toHaveText(String(points));
    await expect(mine.getByTestId('versus-round-steps').locator('[data-side="opponent"]')).toHaveText('0');
    // B reads the same round from the other side.
    const theirs = versusResult(b.page);
    await expect(theirs.getByTestId('versus-round-steps').locator('[data-side="me"]')).toHaveText('0');
    await expect(theirs.getByTestId('versus-round-steps').locator('[data-side="opponent"]')).toHaveText(String(points));

    const state = await duelState(a.page, duelId);
    expect(state.result).toMatchObject({ outcome: 'win', reason: 'completed', winner_id: a.id, forfeited_by: null });
});
