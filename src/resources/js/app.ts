import { createPinia } from 'pinia';
import { createApp } from 'vue';
import '@fontsource/barlow/400.css';
import '@fontsource/barlow/500.css';
import '@fontsource/barlow/600.css';
import '@fontsource/barlow/700.css';
import '@fontsource/barlow-condensed/600.css';
import '@fontsource/barlow-condensed/700.css';
import '@fontsource/barlow-condensed/800.css';
import '../css/app.css';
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

// A session that ended (401 on any API call) sends the player back to the login page.
api.interceptors.response.use(undefined, (error) => {
    const own = (error as { config?: { url?: string } }).config?.url === '/auth/me';
    const meta = router.currentRoute.value.meta;
    if (status(error) === 401 && !own && meta.guest !== true && meta.open !== true) {
        useAuth(pinia).forget();
        void router.push({ name: 'login' });
    }
    return Promise.reject(error);
});

app.mount('#app');
