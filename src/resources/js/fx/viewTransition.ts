// View transitions for route and round changes. This file sits in the entry (router and App code use it), so it
// imports nothing from fx/motion.ts or motion-v and reads the reduced-motion preference from matchMedia itself.
import { nextTick } from 'vue';
import { START_LOCATION, type Router } from 'vue-router';

const REDUCED = '(prefers-reduced-motion: reduce)';

/** True when the browser has view transitions and the player has not asked for reduced motion. */
export function canViewTransition(): boolean {
    return (
        typeof document !== 'undefined' &&
        typeof document.startViewTransition === 'function' &&
        !(typeof matchMedia === 'function' && matchMedia(REDUCED).matches)
    );
}

/**
 * Runs `update` (a state change) inside a view transition when the browser has them and motion is allowed,
 * otherwise directly. Resolves once the DOM shows the new state (Vue has flushed), never waits for the animation:
 * logic never waits for an animation. Rejects when `update` throws.
 */
export async function withViewTransition(update: () => void | Promise<void>): Promise<void> {
    const run = async (): Promise<void> => {
        await update();
        await nextTick();
    };
    if (!canViewTransition()) {
        await run();
        return;
    }
    const transition = document.startViewTransition(run);
    // A skipped transition (a newer one started, or the update failed) rejects these; the DOM update still
    // happened, so there is nothing to report from them.
    transition.ready.catch(() => {});
    transition.finished.catch(() => {});
    await transition.updateCallbackDone;
}

/** The longest a route change holds the old view in a transition when no afterEach or onError comes. */
const SETTLE_MS = 1000;

/**
 * Makes every navigation of `router` (RouterLink, `router.push`/`replace`, back and forward) a view transition.
 * Install it after the app's own `beforeResolve` guards; returns a function that removes it.
 *
 * Why `beforeResolve`: in vue-router 5.5.3 it is the last guard, run after every `beforeEach`, in-component guard
 * and async route component has resolved (`navigate()` in dist/vue-router.js). Guards therefore run as before, with
 * the current view live; only a navigation they let through is wrapped. The hook starts the transition and lets
 * the navigation continue from inside the transition's update callback, once the browser has captured the old
 * view (a frame). The update then ends when `afterEach` (every committed or failed navigation) or `onError` fires
 * and Vue has rendered the new route. An exported `navigate(to)` wrapper around `router.push`, as RouterLink's own
 * `viewTransition` does, would instead freeze the old view while the guards run (auth.load() is an API call), and
 * miss back and forward. Do not also set RouterLink's `viewTransition` prop: that would start a second transition.
 * The first navigation (no old view), reduced motion and browsers without the API pass through untouched.
 */
export function installRouterViewTransitions(router: Router): () => void {
    const pending = new Set<() => void>();
    const settle = (): void => {
        pending.forEach((done) => done());
        pending.clear();
    };

    const offResolve = router.beforeResolve((_to, from) => {
        if (from === START_LOCATION || !canViewTransition()) return;
        return new Promise<void>((proceed) => {
            withViewTransition(
                () =>
                    new Promise<void>((done) => {
                        pending.add(done);
                        proceed();
                        setTimeout(() => {
                            pending.delete(done);
                            done();
                        }, SETTLE_MS);
                    }),
            ).catch(() => {});
        });
    });
    const offAfter = router.afterEach(settle);
    const offError = router.onError(settle);

    return () => {
        offResolve();
        offAfter();
        offError();
        settle();
    };
}
