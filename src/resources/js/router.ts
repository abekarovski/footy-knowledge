import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router';
import { installRouterViewTransitions } from './fx/viewTransition';
import { useAuth } from './stores/auth';

// /dev/kit (every ui/ and kit/ part in every state) exists only where the server wrote the dev-kit meta, which it
// does in the local environment only (app.blade.php). Elsewhere the catch-all sends it to /.
const devKit: RouteRecordRaw[] = document.querySelector('meta[name="dev-kit"]')
    ? [{ path: '/dev/kit', name: 'devkit', component: () => import('./pages/DevKit.vue'), meta: { open: true } }]
    : [];

const router = createRouter({
    history: createWebHistory(),
    routes: [
        // The app shell (nav bar or rail) wraps Home, Leaderboard, My games and Account, and the match (/play) with the rail
        // only (meta.match: no bottom bar, the match page brings its own <main>). Log in, Register and /dev/kit stay
        // outside it.
        {
            path: '/',
            name: 'shell',
            component: () => import('./layouts/AppShell.vue'),
            children: [
                { path: '', name: 'home', component: () => import('./pages/Home.vue') },
                { path: 'play', name: 'play', component: () => import('./pages/Play.vue'), meta: { match: true } },
                { path: 'leaderboard', name: 'leaderboard', component: () => import('./pages/Leaderboard.vue') },
                { path: 'history', name: 'history', component: () => import('./pages/History.vue') },
                { path: 'account', name: 'account', component: () => import('./pages/Account.vue') },
            ],
        },
        { path: '/login', name: 'login', component: () => import('./pages/Login.vue'), meta: { guest: true } },
        { path: '/register', name: 'register', component: () => import('./pages/Register.vue'), meta: { guest: true } },
        ...devKit,
        { path: '/:pathMatch(.*)*', redirect: '/' },
    ],
});

// Guests only see the login and register pages; logged-in players skip them. Open pages are for everyone.
router.beforeEach(async (to) => {
    const auth = useAuth();
    await auth.load();
    if (to.meta.open) return true;
    if (!auth.user && !to.meta.guest) return { name: 'login', query: to.fullPath !== '/' ? { next: to.fullPath } : {} };
    if (auth.user && to.meta.guest) return { name: 'home' };
    return true;
});

// Every navigation is a view transition (a no-op where the browser has none or the player wants less motion).
installRouterViewTransitions(router);

export default router;
