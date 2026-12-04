import type { Locator, Page } from '@playwright/test';
import { bestWord, boardLetters, canMake, DATA, expect, kickOff, nonWord, outOf, register, status, test } from './support';

// The Longest Word board (issue #13): the ring clock, the rack of 12 letters (6 x 2) and the word slots in the stage,
// Delete, Clear, No word and Lock in, the "Your word" input and the status line in the dock. The clock checks run
// on a paused page clock against the real API: the server stamps the stop and the board counts from server time, so
// the 250 ms reveal steps and the under-10 s state are decided by `page.clock.runFor`, not by waiting. The 3 s grace
// after the clock is server-side (LongestWordRound::tick) and unchanged; here the board only must not end the round
// early. Points flights, the intro and the old end-to-end flows are covered by motion.spec.ts, match.spec.ts and
// game.spec.ts.

const REVEAL_MS = 250;
const LETTERS = 12;
const TO_GO = (n: number) => `${n} to go. The clock starts when the last one lands.`;
const OFF_BOARD = 'That word uses letters that aren’t on the board.';
const COUNT_IT = 'It’s a football word, count it';

// Player surnames the catalogue gives (lexicon_words source `entity`, App\Lexicon\EntityLexicon), none of them in
// words.json. A board holds the letters of a pack word of 7 to 10 letters (config game.longest_word), and each of
// those words makes one of these, so every board makes one. Longest first.
const SURNAMES = [
    'FRASER', 'ARNOLD', 'FERRE', 'KOFFI', 'LEWIS', 'MANGA', 'STEIN', 'ADAM', 'BAIN', 'BEST', 'CARR', 'HART',
    'KERR', 'LANE', 'MUSA', 'OSEI', 'PAGE', 'PINA', 'REED', 'REID', 'RICE', 'SALE', 'SOTO',
];

function dock(page: Page): Locator {
    return page.getByTestId('dock');
}

function stage(page: Page): Locator {
    return page.getByTestId('stage');
}

/** The rack's buttons: "Letter X". A used tile stays in the list, disabled. */
function rack(page: Page): Locator {
    return page.getByRole('button', { name: /^Letter [A-Z]$/ });
}

/** The word slots: "Remove letter X". */
function slots(page: Page): Locator {
    return page.getByRole('button', { name: /^Remove letter [A-Z]$/ });
}

function wordInput(page: Page): Locator {
    return page.getByLabel('Your word');
}

/** A new account, on Longest Word with the letters still to pick. */
async function onLongestWord(page: Page): Promise<void> {
    await register(page);
    await kickOff(page);
    await expect(status(page)).toHaveText('Pick the letters');
}

/** A new account, letters stopped, "Make your word": the 12 letters of the rack in board order. */
async function playing(page: Page): Promise<string[]> {
    await onLongestWord(page);
    return boardLetters(page);
}

/**
 * A new account with the page clock paused right before Stop. Returns once Stop has been pressed and the server has
 * answered: the board is in the reveal and no more time passes until the test runs the clock.
 */
async function stoppedOnAPausedClock(page: Page): Promise<void> {
    await page.clock.install();
    await onLongestWord(page);
    await expect(page.getByTestId('round-intro')).toHaveCount(0);
    const now = await page.evaluate(() => Date.now());
    await page.clock.pauseAt(now + 500);

    const stopped = page.waitForResponse((r) => r.url().endsWith('/longest-word/stop') && r.request().method() === 'POST');
    await page.getByRole('button', { name: 'Stop' }).click();
    await stopped;
    await expect(page.getByTestId('rack')).toHaveAttribute('data-phase', 'reveal');
}

/** Counts the submits the board sends. */
function countSubmits(page: Page): { count: () => number } {
    let n = 0;
    page.on('request', (r) => {
        if (r.method() === 'POST' && r.url().endsWith('/longest-word/submit')) n++;
    });
    return { count: () => n };
}

test.describe('Longest Word board', () => {
    test.describe('before the letters are stopped', () => {
        test('Stop is in the dock; the stage holds the clock, the empty slots and the rack, and no input', async ({ page }) => {
            await onLongestWord(page);

            await expect(dock(page).getByRole('button', { name: 'Stop', exact: true })).toBeVisible();
            await expect(stage(page).getByRole('button', { name: 'Stop' })).toHaveCount(0);
            await expect(status(page)).toHaveText('Pick the letters');
            await expect(dock(page).getByText('Tap Stop once and the letters lock in one by one. Then the 60-second clock starts.')).toBeVisible();

            await expect(page.getByTestId('rack-tile')).toHaveCount(LETTERS);
            await expect(rack(page)).toHaveCount(0);
            await expect(page.getByRole('timer')).toBeVisible();
            await expect(page.getByRole('timer')).toHaveAttribute('data-urgent', 'false');
            await expect(page.getByLabel('Your word')).toHaveCount(0);
            await expect(stage(page).getByRole('textbox')).toHaveCount(0);
            await expect(stage(page).getByTestId('status-head')).toHaveCount(0);
        });
    });

    test.describe('while making the word', () => {
        test('the rack is 12 buttons in 2 rows of 6 at the bottom of the stage, the slots sit above it', async ({ page }) => {
            const letters = await playing(page);
            expect(letters).toHaveLength(LETTERS);
            await expect(rack(page)).toHaveCount(LETTERS);

            const boxes = await rack(page).evaluateAll((els) => els.map((e) => e.getBoundingClientRect().toJSON() as DOMRect));
            const rows = [...new Set(boxes.map((b) => Math.round(b.top)))];
            expect(rows, 'two rows of tiles').toHaveLength(2);
            for (const top of rows) expect(boxes.filter((b) => Math.round(b.top) === top), `tiles in the row at ${top}`).toHaveLength(6);
            for (const b of boxes) {
                expect(b.height, 'tile height').toBeGreaterThanOrEqual(48);
                expect(b.width, 'tile width').toBeGreaterThanOrEqual(44);
            }

            const stageBox = (await stage(page).boundingBox())!;
            const rackBottom = Math.max(...boxes.map((b) => b.bottom));
            expect(rackBottom, 'the rack ends at the bottom of the stage').toBeGreaterThan(stageBox.y + stageBox.height - 80);
            expect(rackBottom).toBeLessThanOrEqual(stageBox.y + stageBox.height + 1);

            // The slots are filled by taps: the first one lands above the rack.
            await rack(page).nth(0).click();
            const slot = (await slots(page).first().boundingBox())!;
            expect(slot.y + slot.height, 'the slot is above the rack').toBeLessThanOrEqual(Math.min(...boxes.map((b) => b.top)) + 1);
        });

        test('the clock is a timer with data-urgent and shows 60 before it runs', async ({ page }) => {
            await playing(page);
            const timer = page.getByRole('timer');
            await expect(timer).toBeVisible();
            await expect(timer).toHaveAttribute('data-urgent', 'false');
            await expect(timer).toHaveText(/^\s*(60|59)\s*seconds\s*$/);
        });

        test('tapped letters move rack to slot to rack; a used tile stays as a disabled socket', async ({ page }) => {
            const letters = await playing(page);
            await expect(slots(page)).toHaveCount(0);

            await rack(page).nth(0).click();
            await rack(page).nth(3).click();
            await expect(slots(page)).toHaveText([letters[0], letters[3]]);
            await expect(slots(page).nth(0)).toHaveAccessibleName(`Remove letter ${letters[0]}`);
            await expect(rack(page)).toHaveCount(LETTERS);
            await expect(rack(page).nth(0)).toBeDisabled();
            await expect(rack(page).nth(3)).toBeDisabled();
            await expect(rack(page).nth(1)).toBeEnabled();
            await expect(wordInput(page)).toHaveValue(`${letters[0]}${letters[3]}`);

            // A disabled socket is empty: its letter is not shown there any more.
            await expect(rack(page).nth(0)).toHaveText('');

            // Tapping a slot takes its letter back: the slot goes, the tile is a letter again.
            await slots(page).nth(0).click();
            await expect(slots(page)).toHaveText([letters[3]]);
            await expect(rack(page).nth(0)).toBeEnabled();
            await expect(rack(page).nth(0)).toHaveText(letters[0]);
            await expect(rack(page).nth(3)).toBeDisabled();
            await expect(wordInput(page)).toHaveValue(letters[3]);
        });

        test('a tapped tile is the one that goes dark, also when the same letter sits earlier on the board', async ({ page }) => {
            const letters = await playing(page);
            const dup = letters.findIndex((c, i) => letters.indexOf(c) !== i);
            test.skip(dup < 0, 'this deal has no repeated letter');
            await rack(page).nth(dup).click();
            await expect(rack(page).nth(dup)).toBeDisabled();
            await expect(rack(page).nth(letters.indexOf(letters[dup]))).toBeEnabled();
        });

        test('typing fills the slots and darkens the tiles; Delete takes the last letter, Clear all of them', async ({ page }) => {
            const letters = await playing(page);
            const word = `${letters[0]}${letters[1]}${letters[2]}`;
            await wordInput(page).fill(word.toLowerCase());
            await expect(slots(page)).toHaveText([letters[0], letters[1], letters[2]]);
            await expect(rack(page).nth(0)).toBeDisabled();
            await expect(rack(page).nth(2)).toBeDisabled();

            await dock(page).getByRole('button', { name: 'Delete', exact: true }).click();
            await expect(slots(page)).toHaveCount(2);
            await expect(wordInput(page)).toHaveValue(`${letters[0]}${letters[1]}`);
            await expect(rack(page).nth(2)).toBeEnabled();

            await dock(page).getByRole('button', { name: 'Clear', exact: true }).click();
            await expect(slots(page)).toHaveCount(0);
            await expect(wordInput(page)).toHaveValue('');
            await expect(rack(page).nth(0)).toBeEnabled();
        });

        test('Delete, Clear, No word, Lock in and the "Your word" input are in the dock, never in the stage', async ({ page }) => {
            await playing(page);
            for (const name of ['Delete', 'Clear', 'No word', 'Lock in']) {
                await expect(dock(page).getByRole('button', { name, exact: true }), name).toBeVisible();
                await expect(stage(page).getByRole('button', { name, exact: true }), `${name} in the stage`).toHaveCount(0);
            }
            await expect(dock(page).getByLabel('Your word')).toBeVisible();
            await expect(stage(page).getByRole('textbox')).toHaveCount(0);
            await expect(page.getByLabel('Your word')).toHaveCount(1);
            await expect(page.getByTestId('status-head')).toHaveCount(1);
            await expect(dock(page).getByTestId('status-head')).toHaveText('Make your word');
            await expect(stage(page).getByTestId('status-head')).toHaveCount(0);
            await expect(dock(page).getByText('Tap the letters or type to make a footballer, club or football word.')).toBeVisible();
        });

        test('a word with a letter that is not on the board is refused in the status line and nothing is sent', async ({ page }) => {
            const letters = await playing(page);
            const submits = countSubmits(page);
            const missing = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ'.split('').find((c) => !letters.includes(c))!;
            await wordInput(page).fill(`${letters[0]}${missing}`);
            await dock(page).getByRole('button', { name: 'Lock in', exact: true }).click();
            await expect(dock(page).getByText(OFF_BOARD)).toBeVisible();
            await expect(status(page)).toHaveText('Make your word');
            await expect(wordInput(page)).toBeFocused();
            expect(submits.count()).toBe(0);
        });

        test('Lock in with the tapped letters of the best word scores 2 a letter and shows both words', async ({ page }) => {
            const letters = await playing(page);
            const word = bestWord(letters);
            expect(word.length).toBeGreaterThanOrEqual(7);
            for (const ch of word) await page.getByRole('button', { name: `Letter ${ch}`, exact: true, disabled: false }).first().click();
            await expect(slots(page)).toHaveCount(word.length);
            await expect(wordInput(page)).toHaveValue(word);

            await dock(page).getByRole('button', { name: 'Lock in', exact: true }).click();
            await expect(status(page)).toHaveText(`+${word.length * 2} points`);
            await expect(dock(page).getByText('Nice one.')).toBeVisible();
            await expect(page.getByTestId('your-word')).toHaveText(word);
            await expect(page.getByTestId('computer-word')).toHaveText(/^[A-Z]{7,}$/);
            await expect(stage(page).getByTestId('your-word')).toHaveCount(1);
            await expect(dock(page).getByRole('button', { name: 'Next: Connections' })).toBeVisible();
            await expect(stage(page).getByRole('button', { name: /^Next: / })).toHaveCount(0);

            // The round is over: no more word, no more input, the letters are plain tiles.
            await expect(rack(page)).toHaveCount(0);
            await expect(page.getByLabel('Your word')).toHaveCount(0);
            await expect(slots(page)).toHaveCount(0);
            await expect(page.getByTestId('rack-tile')).toHaveCount(LETTERS);
        });

        test('No word ends the round with no points and an empty word', async ({ page }) => {
            await playing(page);
            await dock(page).getByRole('button', { name: 'No word', exact: true }).click();
            await expect(status(page)).toHaveText('No points');
            await expect(dock(page).getByText('Better luck in the next round.')).toBeVisible();
            await expect(page.getByTestId('your-word')).toHaveText('—');
            await expect(page.getByTestId('computer-word')).toHaveText(/^[A-Z]{3,}$/);
        });

        test.describe('on a phone-sized screen', () => {
            test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

            test('focusing the input, typing and tapping leave the board box unchanged', async ({ page }) => {
                const letters = await playing(page);
                const board = page.getByTestId('board');
                const before = await board.boundingBox();
                const rackBefore = await rack(page).first().boundingBox();

                await wordInput(page).focus();
                await expect(wordInput(page)).toBeFocused();
                expect(await board.boundingBox(), 'board box after focusing the input').toEqual(before);

                await wordInput(page).fill(`${letters[0]}${letters[1]}`);
                await rack(page).nth(5).click();
                await expect(slots(page)).toHaveCount(3);
                expect(await board.boundingBox(), 'board box after filling the slots').toEqual(before);
                expect(await rack(page).first().boundingBox(), 'the rack has not moved').toEqual(rackBefore);
                expect(await page.evaluate(() => document.documentElement.scrollHeight <= window.innerHeight), 'the page does not scroll').toBe(true);
            });
        });
    });

    test.describe('words of the catalogue (real API)', () => {
        test('every pack word that can seed a board makes one of the surnames, and the pack lists none of them', () => {
            const seeds = DATA.words.filter((w) => w.length >= 7 && w.length <= 10);
            expect(seeds.length).toBeGreaterThan(0);
            expect(seeds.filter((seed) => !SURNAMES.some((s) => canMake(s, [...seed])))).toEqual([]);
            expect(SURNAMES.filter((s) => DATA.words.includes(s))).toEqual([]);
        });

        test('a player surname that the board makes is a football word and scores 2 points a letter', async ({ page }) => {
            const letters = await playing(page);
            const surname = SURNAMES.find((s) => canMake(s, letters));
            expect(surname, `a surname the board ${letters.join('')} makes`).toBeDefined();
            const points = surname!.length * 2;

            await wordInput(page).fill(surname!);
            await dock(page).getByRole('button', { name: 'Lock in', exact: true }).click();

            await expect(page.getByTestId('your-word')).toHaveText(surname!);
            await expect(stage(page).getByText(`Your word · ${surname!.length} letters · Football word`)).toBeVisible();
            await expect(status(page)).toHaveText(`+${points} points`);
            await expect(dock(page).getByText('Nice one.')).toBeVisible();
            await expect(page.getByTestId('score')).toHaveText(outOf(points, 190));
            await expect(page.getByRole('button', { name: COUNT_IT })).toHaveCount(0);
        });

        test('letters of the board that form no word are not in the football list and score nothing', async ({ page }) => {
            const letters = await playing(page);
            const own = nonWord(letters);

            await wordInput(page).fill(own);
            await dock(page).getByRole('button', { name: 'Lock in', exact: true }).click();

            await expect(page.getByTestId('your-word')).toHaveText(own);
            await expect(stage(page).getByText(`Your word · ${own.length} letters · Not in the football list`)).toBeVisible();
            await expect(status(page)).toHaveText('No points');
            await expect(dock(page).getByText('Better luck in the next round.')).toBeVisible();
            await expect(page.getByTestId('score')).toHaveText(outOf(0, 190));
            await expect(page.getByRole('button', { name: COUNT_IT })).toBeVisible();
        });
    });

    test.describe('the clock (page clock, real API)', () => {
        test('the letters land one every 250 ms; the clock and Lock in come when the last one has landed', async ({ page }) => {
            test.setTimeout(180_000);
            await stoppedOnAPausedClock(page);

            await expect(status(page)).toHaveText('Stopping the letters…');
            await expect(dock(page).getByRole('button', { name: 'Stop', exact: true })).toBeDisabled();
            await expect(page.getByTestId('rack')).toHaveAttribute('data-phase', 'reveal');
            await expect(wordInput(page)).toHaveCount(0);
            await expect(rack(page)).toHaveCount(0);

            const tiles = page.getByTestId('rack-tile');
            const seen: string[] = [];
            let elapsed = 0;
            // Mid-step checkpoints: the server stamped the stop a few ms before it answered, so k letters are down
            // at 250 k + 125 ms and the next one has not landed yet.
            for (let k = 0; k < LETTERS; k++) {
                const at = REVEAL_MS * k + REVEAL_MS / 2;
                await page.clock.runFor(at - elapsed);
                elapsed = at;
                await expect(dock(page).getByText(/ to go\./), `${at} ms`).toHaveText(TO_GO(LETTERS - k));
                await expect(status(page)).toHaveText('Stopping the letters…');
                const texts = (await tiles.allTextContents()).map((t) => t.trim());
                for (let j = 0; j < k; j++) expect(texts[j], `tile ${j + 1} at ${at} ms`).toMatch(/^[A-Z]$/);
                for (let j = k + 1; j < LETTERS; j++) expect(texts[j], `tile ${j + 1} at ${at} ms`).toBe('?');
                seen.splice(0, seen.length, ...texts.slice(0, k));
            }

            // The twelfth lands at 3000 ms: the round is on, the clock reads 60.
            await page.clock.runFor(REVEAL_MS * LETTERS + REVEAL_MS / 2 - elapsed);
            await expect(status(page)).toHaveText('Make your word');
            await expect(page.getByTestId('rack')).toHaveAttribute('data-phase', 'play');
            await expect(rack(page)).toHaveCount(LETTERS);
            await expect(wordInput(page)).toBeVisible();
            await expect(page.getByRole('timer')).toHaveText(/^\s*60\s*seconds\s*$/);
            const letters = (await rack(page).allTextContents()).map((t) => t.trim());
            expect(letters.slice(0, seen.length), 'a letter that landed does not change').toEqual(seen);
        });

        test('the ring turns urgent under 10 s and not before; the board does not end the round early', async ({ page }) => {
            test.setTimeout(180_000);
            await stoppedOnAPausedClock(page);
            const submits = countSubmits(page);
            const timer = page.getByRole('timer');

            // 3000 ms of reveal plus 125 ms into the clock, then up to 10.4 s left.
            await page.clock.runFor(3125);
            await expect(status(page)).toHaveText('Make your word');
            await expect(timer).toHaveAttribute('data-urgent', 'false');
            await page.clock.runFor(49_475);
            await expect(timer).toHaveText(/^\s*(11|10)\s*seconds\s*$/);
            await expect(timer).toHaveAttribute('data-urgent', 'false');

            // 8.5 s left: 9 on the face, urgent.
            await page.clock.runFor(1900);
            await expect(timer).toHaveText(/^\s*9\s*seconds\s*$/);
            await expect(timer).toHaveAttribute('data-urgent', 'true');
            await page.clock.runFor(1000);
            await expect(timer).toHaveText(/^\s*8\s*seconds\s*$/);
            await expect(timer).toHaveAttribute('data-urgent', 'true');

            // Half a second before the end the round is still open: the 3 s of grace after it belong to the server.
            await page.clock.runFor(7000);
            await expect(status(page)).toHaveText('Make your word');
            await expect(timer).toHaveText(/^\s*1\s*seconds\s*$/);
            await expect(dock(page).getByRole('button', { name: 'Lock in', exact: true })).toBeEnabled();
            expect(submits.count(), 'nothing is sent before the clock is out').toBe(0);
        });

        test('time up locks in the typed word when its letters are on the board', async ({ page }) => {
            test.setTimeout(180_000);
            await stoppedOnAPausedClock(page);
            await page.clock.runFor(3125);
            await expect(status(page)).toHaveText('Make your word');
            const letters = (await rack(page).allTextContents()).map((t) => t.trim());
            const own = nonWord(letters);
            await wordInput(page).fill(own);

            await page.clock.runFor(60_000);
            await expect(page.getByTestId('your-word')).toHaveText(own);
            await expect(status(page)).toHaveText('No points');
            await expect(page.getByText('Not in the football list')).toBeVisible();
        });

        test('time up with nothing typed ends the round with no word', async ({ page }) => {
            test.setTimeout(180_000);
            await stoppedOnAPausedClock(page);
            await page.clock.runFor(3125);
            await expect(status(page)).toHaveText('Make your word');
            await page.clock.runFor(60_000);
            await expect(status(page)).toHaveText('No points');
            await expect(page.getByTestId('your-word')).toHaveText('—');
        });
    });

    test.describe('with motion on', () => {
        test.use({ reducedMotion: 'no-preference' });

        /** Skips the round intro with a key press (it also reaches the board). */
        async function skipIntro(page: Page): Promise<void> {
            await page.getByTestId('round-intro').waitFor({ state: 'visible', timeout: 10_000 });
            await page.keyboard.press('Shift');
            await expect(page.getByTestId('round-intro')).toHaveCount(0);
        }

        test('a tapped letter travels to its slot and back by transform and opacity only, and taps are never blocked', async ({ page }) => {
            // Record every Element.animate call of the board from before the page's own scripts run.
            await page.addInitScript(() => {
                const w = window as unknown as { __flights: { keys: string[]; duration: number }[] };
                w.__flights = [];
                const animate = Element.prototype.animate;
                Element.prototype.animate = function (keyframes, options) {
                    const list = (Array.isArray(keyframes) ? keyframes : []) as Record<string, unknown>[];
                    w.__flights.push({
                        keys: [...new Set(list.flatMap((k) => Object.keys(k)))],
                        duration: Number(typeof options === 'number' ? options : (options?.duration ?? 0)),
                    });
                    return animate.call(this, keyframes, options);
                };
            });
            await register(page);
            await kickOff(page);
            await skipIntro(page);
            await boardLetters(page);
            // Only the board's own flights count, not the intro's or a sheet's.
            await page.evaluate(() => ((window as unknown as { __flights: unknown[] }).__flights.length = 0));

            await rack(page).nth(0).click();
            // The tap is already a word letter; a second tap during the flight is not lost either.
            await rack(page).nth(1).click();
            await expect(slots(page)).toHaveCount(2);
            await slots(page).nth(0).click();
            await expect(slots(page)).toHaveCount(1);
            await expect(rack(page).nth(0)).toBeEnabled();

            const flights = await page.evaluate(() => (window as unknown as { __flights: { keys: string[]; duration: number }[] }).__flights);
            expect(flights.length, 'a flight per tap').toBeGreaterThanOrEqual(3);
            for (const f of flights) {
                for (const k of f.keys) expect(['offset', 'easing', 'composite', 'transform', 'opacity'], `keyframe key ${k}`).toContain(k);
            }
            expect(flights.some((f) => f.keys.includes('transform') && f.duration === 260), 'a 260 ms transform flight').toBe(true);

            // No running animation on the board uses anything but transform and opacity.
            const props = await page.getByTestId('board').evaluate((el) =>
                el
                    .getAnimations({ subtree: true })
                    .flatMap((a) => (a.effect as KeyframeEffect).getKeyframes())
                    .flatMap((k) => Object.keys(k))
                    .filter((k) => !['offset', 'computedOffset', 'easing', 'composite', 'transform', 'opacity'].includes(k)),
            );
            expect(props).toEqual([]);
        });

        test('under 10 s the ring pulses once a second; before that it does not', async ({ page }) => {
            test.setTimeout(180_000);
            await page.clock.install();
            await register(page);
            await kickOff(page);
            await skipIntro(page);
            const now = await page.evaluate(() => Date.now());
            await page.clock.pauseAt(now + 500);

            const stopped = page.waitForResponse((r) => r.url().endsWith('/longest-word/stop') && r.request().method() === 'POST');
            await page.getByRole('button', { name: 'Stop' }).click();
            await stopped;
            await page.clock.runFor(3125);
            await expect(status(page)).toHaveText('Make your word');

            const pulses = () =>
                page.getByRole('timer').evaluate((el) =>
                    el.getAnimations({ subtree: true }).map((a) => {
                        const t = (a.effect as KeyframeEffect).getTiming();
                        const keys = (a.effect as KeyframeEffect).getKeyframes().flatMap((k) => Object.keys(k));
                        return { duration: Number(t.duration), iterations: t.iterations, keys: [...new Set(keys)].sort() };
                    }),
                );
            expect((await pulses()).filter((p) => p.iterations === Infinity)).toEqual([]);

            await page.clock.runFor(51_500);
            await expect(page.getByRole('timer')).toHaveAttribute('data-urgent', 'true');
            const running = (await pulses()).filter((p) => p.iterations === Infinity);
            expect(running).toHaveLength(1);
            expect(running[0].duration).toBe(1000);
            expect(running[0].keys.filter((k) => !['composite', 'computedOffset', 'easing', 'offset'].includes(k))).toEqual(['opacity', 'transform']);
        });
    });
});
