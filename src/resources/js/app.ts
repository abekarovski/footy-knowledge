import { createPinia } from 'pinia';
import { createApp } from 'vue';
import '../css/tokens.css';
import '../css/base.css';
import { api, status } from './api';
import App from './App.vue';
import { captureInstallPrompt } from './pwa/installPrompt';
import router from './router';
import { useAuth } from './stores/auth';

const app = createApp(App);
const pinia = createPinia();
app.use(pinia);

// A session that ended (401 on any API call) sends the player back to the login page and forgets the game, as logging
// out does: after the next login /play reads the game from the server. The game store is imported on demand so it stays
// out of the entry chunk (budget.spec.ts); AppShell does not import it, so on a signed-in page the store is loaded by
// Home, My games, Play or Account (not by Leaderboard). A guest whose session ended (its row was pruned) has no login to
// go to: the page reloads and the router guard makes a new guest.
api.interceptors.response.use(undefined, (error) => {
    const own = (error as { config?: { url?: string } }).config?.url === '/auth/me';
    const meta = router.currentRoute.value.meta;
    if (status(error) === 401 && !own && meta.guest !== true && meta.open !== true) {
        if (useAuth(pinia).user?.guest) {
            window.location.reload();
            return Promise.reject(error);
        }
        useAuth(pinia).forget();
        void import('./stores/game').then(({ useGame }) => useGame(pinia).clear());
        void router.push({ name: 'login' });
    }
    return Promise.reject(error);
});

// Chrome fires beforeinstallprompt once per page load, often before Home's or Account's chunk has loaded: the event is
// kept from the start for the Install app button.
captureInstallPrompt();

// The service worker (the offline screen, issue #63) is registered from a lazy chunk once the page has loaded, so the
// registration stays out of the entry (budget.spec.ts). Only in a build: the dev server writes no public/build/sw.js.
if (import.meta.env.PROD && 'serviceWorker' in navigator) {
    window.addEventListener('load', () => void import('./pwa/register').then((m) => m.registerServiceWorker()).catch(() => {}), { once: true });
}

// A public page the server rendered for a visitor (/, /games/<key>; SpaController) stays as it is: no router, no
// mount, so no guest player is made by reading it. Only when the API knows a player does the app take the page over.
async function boot(): Promise<void> {
    if (document.querySelector('#app > [data-public]')) {
        const auth = useAuth(pinia);
        try {
            await auth.load();
        } catch {
            return;
        }
        if (!auth.user) return;
    }
    app.use(router);
    app.mount('#app');
}

void boot();
