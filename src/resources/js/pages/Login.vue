<script setup lang="ts">
import { ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { errorMessage } from '../api';
import TitleBand from '../components/TitleBand.vue';
import { useAuth } from '../stores/auth';

const auth = useAuth();
const router = useRouter();
const route = useRoute();
const email = ref('');
const password = ref('');
const remember = ref(true);
const error = ref('');
const busy = ref(false);

async function submit(): Promise<void> {
    busy.value = true;
    error.value = '';
    try {
        await auth.login(email.value, password.value, remember.value);
        const next = typeof route.query.next === 'string' && route.query.next.startsWith('/') ? route.query.next : '/';
        await router.push(next);
    } catch (e) {
        error.value = errorMessage(e, 'Could not log in.');
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <TitleBand />
    <div class="auth">
        <form class="card" @submit.prevent="submit">
            <h2>Log in</h2>
            <p class="sub">Five games, one score. Pick up where you left off.</p>
            <label for="email">Email</label>
            <input id="email" v-model="email" type="email" autocomplete="email" required />
            <label for="password">Password</label>
            <input id="password" v-model="password" type="password" autocomplete="current-password" required />
            <label class="check"><input v-model="remember" type="checkbox" /> Keep me logged in</label>
            <p v-if="error" class="err" role="alert">{{ error }}</p>
            <div class="actions"><button class="primary" type="submit" :disabled="busy">Log in</button></div>
            <p class="switch">New here? <RouterLink to="/register">Create an account</RouterLink></p>
        </form>
    </div>
</template>
