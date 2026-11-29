import { createPinia } from 'pinia';
import { createApp } from 'vue';
import '../css/tokens.css';
import '../css/base.css';
import { api, status } from './api';
import App from './App.vue';
import router from './router';
import { useAuth } from './stores/auth';

const app = createApp(App);
const pinia = createPinia();
app.use(pinia);
app.use(router);

// A session that ended (401 on any API call) sends the player back to the login page and forgets the game, as logging
// out does: after the next login /play reads the game from the server. The game store is imported on demand so it stays
// out of the entry chunk (budget.spec.ts); AppShell does not import it, so on a signed-in page the store is loaded by
// Home, My games, Play or Account (not by Leaderboard).
api.interceptors.response.use(undefined, (error) => {
    const own = (error as { config?: { url?: string } }).config?.url === '/auth/me';
    const meta = router.currentRoute.value.meta;
    if (status(error) === 401 && !own && meta.guest !== true && meta.open !== true) {
        useAuth(pinia).forget();
        void import('./stores/game').then(({ useGame }) => useGame(pinia).clear());
        void router.push({ name: 'login' });
    }
    return Promise.reject(error);
});

app.mount('#app');
