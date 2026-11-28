import { test } from './support';

// Motion-on smoke for issue #13. Runs only in the motion project (Pixel 7, reducedMotion 'no-preference'); the
// chromium and mobile projects ignore this file. Every test is fixme until its stage un-fixmes it, sees it fail,
// then builds what makes it pass.

test.describe('stage 3', () => {
    test.describe('round intro', () => {
        test.fixme('round-intro shows when a round opens for the first time', async () => {});
        test.fixme('round-intro disappears within 200 ms of a tap', async () => {});
        test.fixme('round-intro does not show again for a round already opened', async () => {});
    });

    test.describe('points', () => {
        test.fixme('points-fly shows "+10" after a right Quickfire answer', async () => {});
        test.fixme('points-fly shows "-5" after a wrong Quickfire answer', async () => {});
        test.fixme('score ends at the new total after the flights', async () => {});
    });

    test.describe('view transitions', () => {
        test.fixme('document.startViewTransition runs on a route change', async () => {});
        test.fixme('document.startViewTransition runs on a round change', async () => {});
    });
});

test.describe('stage 4', () => {
    test.describe('no tap lost', () => {
        test.fixme('Open field A2 clicked during the A1 flip opens too', async () => {});
        test.fixme('the next left item clicked during the Connections line draw becomes aria-pressed', async () => {});
    });

    test.describe('checking state', () => {
        test.fixme('with associations/open delayed 1500 ms the field has aria-busy="true" within 100 ms', async () => {});
        test.fixme('with associations/open delayed 1500 ms the field opens when the response arrives', async () => {});
    });

    test.describe('keyframes', () => {
        test.fixme('after each animated action every keyframe key is transform, opacity or timing', async () => {});
    });
});

test.describe('stage 5', () => {
    test.describe('confetti', () => {
        test.fixme('the first finished game with a total above 0 adds a canvas', async () => {});
        test.fixme('a finished game with a total of 0 adds no canvas', async () => {});
        test.fixme('a later game below the previous best adds no canvas', async () => {});
    });

    test.describe('haptics', () => {
        test.fixme('a stub on navigator.vibrate records calls on game events', async () => {});
        test.fixme('with navigator.vibrate deleted no page error occurs', async () => {});
    });
});
