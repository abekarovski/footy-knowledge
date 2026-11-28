import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router';
import { useAuth } from './stores/auth';

// /dev/kit (every ui/ and kit/ part in every state) exists only where the server wrote the dev-kit meta, which it
// does in the local environment only (app.blade.php). Elsewhere the catch-all sends it to /.
const devKit: RouteRecordRaw[] = document.querySelector('meta[name="dev-kit"]')
    ? [{ path: '/dev/kit', name: 'devkit', component: () => import('./pages/DevKit.vue'), meta: { open: true } }]
    : [];

const router = createRouter({
    history: createWebHistory(),
    routes: [
        { path: '/', name: 'play', component: () => import('./pages/Play.vue') },
        { path: '/leaderboard', name: 'leaderboard', component: () => import('./pages/Leaderboard.vue') },
        { path: '/history', name: 'history', component: () => import('./pages/History.vue') },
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
    if (auth.user && to.meta.guest) return { name: 'play' };
    return true;
});

export default router;
