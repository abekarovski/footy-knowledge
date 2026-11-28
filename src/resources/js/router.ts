import { createRouter, createWebHistory } from 'vue-router';
import { useAuth } from './stores/auth';

const router = createRouter({
    history: createWebHistory(),
    routes: [
        { path: '/', name: 'play', component: () => import('./pages/Play.vue') },
        { path: '/leaderboard', name: 'leaderboard', component: () => import('./pages/Leaderboard.vue') },
        { path: '/history', name: 'history', component: () => import('./pages/History.vue') },
        { path: '/login', name: 'login', component: () => import('./pages/Login.vue'), meta: { guest: true } },
        { path: '/register', name: 'register', component: () => import('./pages/Register.vue'), meta: { guest: true } },
        { path: '/:pathMatch(.*)*', redirect: '/' },
    ],
});

// Guests only see the login and register pages; logged-in players skip them.
router.beforeEach(async (to) => {
    const auth = useAuth();
    await auth.load();
    if (!auth.user && !to.meta.guest) return { name: 'login', query: to.fullPath !== '/' ? { next: to.fullPath } : {} };
    if (auth.user && to.meta.guest) return { name: 'play' };
    return true;
});

export default router;
