<script setup lang="ts">
import { ref } from 'vue';
import { useRouter } from 'vue-router';
import { errorMessage } from '../api';
import TitleBand from '../components/TitleBand.vue';
import { useAuth } from '../stores/auth';

const auth = useAuth();
const router = useRouter();
const name = ref('');
const email = ref('');
const password = ref('');
const confirmation = ref('');
const error = ref('');
const busy = ref(false);

async function submit(): Promise<void> {
    busy.value = true;
    error.value = '';
    try {
        await auth.register(name.value, email.value, password.value, confirmation.value);
        await router.push('/');
    } catch (e) {
        error.value = errorMessage(e, 'Could not create the account.');
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <TitleBand />
    <div class="auth">
        <form class="card" @submit.prevent="submit">
            <h2>Create an account</h2>
            <p class="sub">Your name goes on the score bar and the leaderboard.</p>
            <label for="name">Your name</label>
            <input id="name" v-model="name" type="text" maxlength="20" autocomplete="nickname" required />
            <label for="email">Email</label>
            <input id="email" v-model="email" type="email" autocomplete="email" required />
            <label for="password">Password</label>
            <input id="password" v-model="password" type="password" autocomplete="new-password" minlength="8" required />
            <label for="password2">Password again</label>
            <input id="password2" v-model="confirmation" type="password" autocomplete="new-password" minlength="8" required />
            <p v-if="error" class="err" role="alert">{{ error }}</p>
            <div class="actions"><button class="primary" type="submit" :disabled="busy">Create account</button></div>
            <p class="switch">Already playing? <RouterLink to="/login">Log in</RouterLink></p>
        </form>
    </div>
</template>
