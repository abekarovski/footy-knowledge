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
        // The app shell (nav bar or rail) wraps Home, Games, Leaderboard, Stats, Friends and Account, and the match
        // (/play), a single game's play (/games/:key/play) and a battle (/versus/play) with the rail only (meta.match: no
        // bottom bar, the match page brings its own <main>). Log in, Register, /privacy, /terms and /dev/kit stay outside
        // it: they have no nav, and opening them makes no guest player. Neither does reading / or a game's page as a
        // visitor: the server renders those and the app is not mounted on them (app.ts). meta.account: Friends, a friend's profile,
        // Account and Versus, which a guest does not get.
        {
            path: '/',
            name: 'shell',
            component: () => import('./layouts/AppShell.vue'),
            children: [
                { path: '', name: 'home', component: () => import('./pages/Home.vue') },
                { path: 'play', name: 'play', component: () => import('./pages/Play.vue'), meta: { match: true } },
                { path: 'leaderboard', name: 'leaderboard', component: () => import('./pages/Leaderboard.vue') },
                { path: 'stats', name: 'stats', component: () => import('./pages/Stats.vue') },
                { path: 'history', redirect: '/stats' },
                { path: 'games', name: 'games', component: () => import('./pages/Games.vue') },
                {
                    path: 'games/:key',
                    name: 'game',
                    component: () => import('./pages/GameDetail.vue'),
                    props: (r) => ({ game: r.params.key }),
                },
                {
                    path: 'games/:key/leaderboard',
                    name: 'game-leaderboard',
                    component: () => import('./pages/Leaderboard.vue'),
                    props: (r) => ({ game: r.params.key }),
                },
                {
                    path: 'games/:key/play',
                    name: 'game-play',
                    component: () => import('./pages/Play.vue'),
                    meta: { match: true },
                },
                // Versus (1v1 battles): the challenge page, the battle on the match screen (meta.match like /play), the
                // history and one finished battle. Not in the nav: Home's Versus card and the invite banner lead here.
                { path: 'versus', name: 'versus', component: () => import('./pages/Versus.vue'), meta: { account: true } },
                {
                    path: 'versus/play',
                    name: 'versus-play',
                    component: () => import('./pages/Play.vue'),
                    meta: { match: true, account: true },
                },
                { path: 'versus/history', name: 'versus-history', component: () => import('./pages/VersusHistory.vue'), meta: { account: true } },
                {
                    path: 'versus/:id(\\d+)',
                    name: 'versus-battle',
                    component: () => import('./pages/VersusBattle.vue'),
                    props: (r) => ({ id: Number(r.params.id) }),
                    meta: { account: true },
                },
                { path: 'account', name: 'account', component: () => import('./pages/Account.vue'), meta: { account: true } },
                { path: 'friends', name: 'friends', component: () => import('./pages/Friends.vue'), meta: { account: true } },
                {
                    path: 'friends/:id(\\d+)',
                    name: 'friend',
                    component: () => import('./pages/FriendProfile.vue'),
                    props: (r) => ({ id: Number(r.params.id) }),
                    meta: { account: true },
                },
            ],
        },
        { path: '/login', name: 'login', component: () => import('./pages/Login.vue'), meta: { guest: true } },
        { path: '/register', name: 'register', component: () => import('./pages/Register.vue'), meta: { guest: true } },
        // Open to guests and players (Google's OAuth review reads them without a login): no redirect either way.
        { path: '/privacy', name: 'privacy', component: () => import('./pages/Privacy.vue'), meta: { open: true } },
        { path: '/terms', name: 'terms', component: () => import('./pages/Terms.vue'), meta: { open: true } },
        ...devKit,
        { path: '/:pathMatch(.*)*', redirect: '/' },
    ],
});

// A visitor without a session who opens a shell page is signed in as a guest player; when that fails (the rate limit of
// POST /api/guest) they get the login page. The exception is / and a game's page, which the server renders for a visitor:
// a navigation there from another path loads the server page. An account page (meta.account) makes no guest: a visitor
// goes to the login page, a guest to Register. Log in and Register (meta.guest) are for visitors and guests; accounts
// skip them. Open pages are for everyone.
router.beforeEach(async (to) => {
    const auth = useAuth();
    await auth.load();
    if (to.meta.open) return true;
    const login = { name: 'login', query: to.fullPath !== '/' ? { next: to.fullPath } : {} };
    if (!auth.user) {
        if (to.meta.guest) return true;
        // / and a game's page are rendered by the server for a visitor: coming from another path, load that page (no
        // guest is made). On the path the server answered with the shell itself, go on as before.
        if ((to.name === 'home' || to.name === 'game') && to.path !== window.location.pathname) {
            window.location.assign(to.fullPath);
            return false;
        }
        return to.meta.account || !(await auth.startGuest()) ? login : true;
    }
    if (auth.user.guest) return to.meta.account ? { name: 'register' } : true;
    return to.meta.guest ? { name: 'home' } : true;
});

// The /games/:key pages exist only for the games the app has a board for; any other key goes to the Games page. A
// global guard, not beforeEnter: that one does not run when only :key changes on the same route. The registry is
// imported on demand so it stays out of the entry chunk (budget.spec.ts).
router.beforeEach(async (to) => {
    if (!('key' in to.params)) return true;
    const { registry } = await import('./components/games/registry');
    return Object.hasOwn(registry, String(to.params.key)) ? true : { name: 'games' };
});

// The server renders the title of the path it answered (App\Seo\SitePages), which is what crawlers read. It shows
// while the player is on that path, also when they come back to it; a navigation, a redirect included, that lands
// anywhere else shows the site name, as every page did before the server titles.
const serverPath = window.location.pathname;
const serverTitle = document.title;
router.afterEach((to, _from, failure) => {
    if (!failure) document.title = to.path === serverPath ? serverTitle : 'Footy Knowledge';
});

// Every navigation is a view transition (a no-op where the browser has none or the player wants less motion).
installRouterViewTransitions(router);

export default router;
