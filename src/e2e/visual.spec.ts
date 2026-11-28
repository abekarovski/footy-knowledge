import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { test } from './support';

// Screenshot baselines for issue #13, chromium project only (the mobile project leaves out @visual). Every /api/**
// call is stubbed with the fixtures below and the clock is frozen, so a screenshot depends on the code alone.
// Baselines: `--update-snapshots --grep @visual` in the e2e container, once a screen is done. Every test is fixme
// until its stage un-fixmes it, sees it fail, then builds what makes it pass.

/** A stubbed API response, recorded from the real API (src/e2e/fixtures). Fixtures carry no unrevealed answer. */
function fixture(name: string): unknown {
    return JSON.parse(readFileSync(fileURLToPath(new URL(`./fixtures/${name}`, import.meta.url)), 'utf8'));
}

// Loaded when the file is collected, so a missing or broken fixture fails at once. The tests stub /api/** with them.
const API = {
    me: fixture('me.json'),
    noGame: fixture('no-game.json'),
    currentGame: fixture('current-game.json'),
    finishedGame: fixture('finished-game.json'),
    leaderboard: fixture('leaderboard.json'),
    myGames: fixture('my-games.json'),
};

const VIEWPORTS = [
    { width: 390, height: 844 },
    { width: 1280, height: 800 },
];

const visual = { tag: '@visual' };

for (const v of VIEWPORTS) {
    test.describe(`${v.width}x${v.height}`, visual, () => {
        test.use({ viewport: v, hasTouch: v.width < 768 });

        test.describe('stage 1', () => {
            test.fixme('/dev/kit (full page)', async () => {});
        });

        test.describe('stage 2', () => {
            test.fixme('Log in', async () => {});
            test.fixme('Register', async () => {});
            test.fixme('Home with a game in progress', async () => {});
            test.fixme('Home without a game', async () => {});
            test.fixme('Leaderboard', async () => {});
            test.fixme('My games', async () => {});
            test.fixme('confirm sheet', async () => {});
            test.fixme('retry screen', async () => {});
        });

        test.describe('stage 3', () => {
            test.fixme('Full Time', async () => {});
        });

        test.describe('stage 4', () => {
            test.fixme('Longest Word board', async () => {});
            test.fixme('Connections board', async () => {});
            test.fixme('Quickfire board', async () => {});
            test.fixme('Step by Step board', async () => {});
            test.fixme('Associations board', async () => {});
        });
    });
}
