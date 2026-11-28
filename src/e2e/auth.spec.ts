import { currentRound, expect, expectGameLoaded, expectHomeWithoutGame, kickOff, login, logout, newPlayer, outOf, register, status, tab, test } from './support';

test('a guest is sent to the login page, from any page', async ({ page }) => {
    await page.goto('/');
    await expect(page).toHaveURL(/\/login$/);
    await expect(page.getByRole('heading', { name: 'Log in' })).toBeVisible();

    await page.goto('/leaderboard');
    await expect(page).toHaveURL(/\/login\?next=\/leaderboard$/);
});

test('a new player registers, lands on Home and kicks off a game right away', async ({ page }) => {
    const player = await register(page);
    await expect(page.getByRole('link', { name: 'Continue match' })).toHaveCount(0);
    await kickOff(page);

    await expect(page).toHaveURL(/\/play$/);
    await expect(page.getByTestId('player-name')).toHaveText(player.name);
    await expect(page.getByTestId('score')).toHaveText(outOf(0, 194));
    await expect(currentRound(page, 'Longest Word')).toBeVisible();
    await expect(status(page)).toHaveText('Pick the letters');
});

test('registration refuses a taken email and mismatched passwords', async ({ page }) => {
    const player = await register(page);
    await logout(page);

    await page.goto('/register');
    await page.getByLabel('Your name').fill('Someone');
    await page.getByLabel('Email').fill(player.email);
    await page.getByLabel('Password', { exact: true }).fill('password-one');
    await page.getByLabel('Password again').fill('password-two');
    await page.getByRole('button', { name: 'Create account' }).click();

    await expect(page.getByRole('alert')).toBeVisible();
    await expect(page).toHaveURL(/\/register$/);
});

test('a wrong password is refused, the right one resumes the same game', async ({ page }) => {
    const player = await register(page);
    await kickOff(page);
    await tab(page, 'Step by Step');
    await page.getByRole('button', { name: 'Next step' }).click();
    await expect(status(page)).toHaveText('Step 2 · worth 18');
    await logout(page);

    await login(page, { ...player, password: 'not-the-password' });
    await expect(page.getByRole('alert')).toBeVisible();
    await expect(page).toHaveURL(/\/login$/);

    await login(page, player);
    await expect(page).toHaveURL(/\/$/);
    await page.getByRole('link', { name: 'Continue match' }).click();
    await expect(page).toHaveURL(/\/play$/);
    await expectGameLoaded(page);
    await tab(page, 'Step by Step');
    await expect(status(page)).toHaveText('Step 2 · worth 18');
});

test('login sends the player back to the page they asked for', async ({ page }) => {
    const player = await register(page);
    await logout(page);

    await page.goto('/history');
    await expect(page).toHaveURL(/\/login\?next=\/history$/);
    await page.getByLabel('Email').fill(player.email);
    await page.getByLabel('Password', { exact: true }).fill(player.password);
    await page.getByRole('button', { name: 'Log in' }).click();

    await expect(page).toHaveURL(/\/history$/);
    await expect(page.getByRole('heading', { name: 'My games' })).toBeVisible();
    await expect(page.getByText('No finished games yet.')).toBeVisible();
});

test('a logged-in player skips the login page', async ({ page }) => {
    await register(page, newPlayer());
    await page.goto('/login');
    await expectHomeWithoutGame(page);

    await page.goto('/register');
    await expectHomeWithoutGame(page);
});
