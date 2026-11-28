import { test } from './support';

// Layout checks for issue #13, chromium project only (the config keeps this file out of mobile). Each viewport sets
// its own size; below 768 px the page gets touch. Every test is fixme until its stage un-fixmes it, sees it fail,
// then builds what makes it pass.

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

test.describe('stage 2', () => {
    for (const v of VIEWPORTS) {
        test.describe(size(v), () => {
            test.use(viewport(v));

            test.fixme('every screen: no horizontal overflow (scrollWidth <= innerWidth)', async () => {});
            test.fixme('every screen: every visible button, link, input and tab is at least 44x44', async () => {});
        });
    }

    test.describe('390x844', () => {
        test.use(viewport({ width: 390, height: 844 }));

        test.fixme('app-nav touches the bottom edge on /, /leaderboard and /history', async () => {});
        test.fixme('app-nav is hidden on /play', async () => {});
        test.fixme('the confirm sheet spans the bottom', async () => {});
    });

    test.describe('1280x800', () => {
        test.use(viewport({ width: 1280, height: 800 }));

        test.fixme('app-nav is the left rail', async () => {});
        test.fixme('the confirm sheet is centred', async () => {});
    });
});

test.describe('stage 4', () => {
    for (const v of VIEWPORTS) {
        test.describe(size(v), () => {
            test.use(viewport(v));

            test.fixme('every round: the board box is inside the viewport', async () => {});
            test.fixme('every round: the dock is visible', async () => {});
            test.fixme('every round: no horizontal overflow (scrollWidth <= innerWidth)', async () => {});
            test.fixme('every round: every visible button, link, input and tab is at least 44x44', async () => {});
        });
    }

    test.describe('390x844', () => {
        test.use(viewport({ width: 390, height: 844 }));

        test.fixme('during play the document does not scroll (scrollHeight <= innerHeight)', async () => {});
        test.fixme('focusing the dock input leaves the board box unchanged', async () => {});
    });

    for (const v of [
        { width: 390, height: 560 },
        { width: 844, height: 390 },
    ]) {
        test.describe(`${size(v)} HUD fold`, () => {
            test.use(viewport(v));

            test.fixme('ScoreBug and RoundRail tops are equal', async () => {});
            test.fixme('the stage scrolls inside itself', async () => {});
            test.fixme('the dock is visible', async () => {});
        });
    }

    test.describe('1280x800', () => {
        test.use(viewport({ width: 1280, height: 800 }));

        test.fixme('round-list, board and side-panel are visible side by side', async () => {});
        test.fixme('the side panel shows the rule, tried guesses and leaderboard rows', async () => {});
    });

    test.describe('layout shift', () => {
        test.fixme('no layout shift without recent input during a scripted Quickfire round and Associations opens', async () => {});
        test.fixme('board and dock boxes stay equal across those actions', async () => {});
    });
});
