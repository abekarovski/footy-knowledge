<script setup lang="ts">
import { ref } from 'vue';
import { useRouter } from 'vue-router';
import { errorMessage } from '../api';
import LegalLinks from '../components/LegalLinks.vue';
import { fieldErrors } from '../composables/fieldErrors';
import { GOOGLE_REDIRECT, googleEnabled } from '../google';
import BaseButton from '../ui/BaseButton.vue';
import Icon from '../ui/Icon.vue';
import { useAuth } from '../stores/auth';

const auth = useAuth();
const router = useRouter();
const name = ref('');
const email = ref('');
const password = ref('');
const confirmation = ref('');
const error = ref('');
const fields = ref<Record<string, string>>({});
const shown = ref(false);
const busy = ref(false);

function clear(field: string): void {
    delete fields.value[field];
}

async function submit(): Promise<void> {
    if (busy.value) return;
    busy.value = true;
    error.value = '';
    fields.value = {};
    try {
        await auth.register(name.value, email.value, password.value, confirmation.value);
        await router.push('/');
    } catch (e) {
        error.value = errorMessage(e, 'Could not create the account.');
        fields.value = fieldErrors(e);
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <main class="ap floodlit">
        <h1 class="ap-brand t-display">Footy Knowledge</h1>
        <form class="ap-card" @submit.prevent="submit">
            <h2 class="ap-title t-display">Create an account</h2>
            <p class="ap-sub">Your name goes on the score bar and the leaderboard.</p>

            <label class="ap-label" for="name">Your name</label>
            <input
                id="name"
                v-model="name"
                class="ap-input"
                type="text"
                maxlength="30"
                autocomplete="nickname"
                required
                :aria-invalid="fields.name ? 'true' : undefined"
                :aria-describedby="fields.name ? 'name-error' : undefined"
                @input="clear('name')"
            />
            <p v-if="fields.name" id="name-error" class="ap-field-error" data-testid="field-error">{{ fields.name }}</p>

            <label class="ap-label" for="email">Email</label>
            <input
                id="email"
                v-model="email"
                class="ap-input"
                type="email"
                autocomplete="email"
                required
                :aria-invalid="fields.email ? 'true' : undefined"
                :aria-describedby="fields.email ? 'email-error' : undefined"
                @input="clear('email')"
            />
            <p v-if="fields.email" id="email-error" class="ap-field-error" data-testid="field-error">{{ fields.email }}</p>

            <label class="ap-label" for="password">Password</label>
            <div class="ap-pass">
                <input
                    id="password"
                    v-model="password"
                    class="ap-input"
                    :type="shown ? 'text' : 'password'"
                    autocomplete="new-password"
                    minlength="8"
                    required
                    :aria-invalid="fields.password ? 'true' : undefined"
                    :aria-describedby="fields.password ? 'password-error' : undefined"
                    @input="clear('password')"
                />
                <button class="ap-eye" type="button" aria-label="Show password" :aria-pressed="shown ? 'true' : 'false'" @click="shown = !shown">
                    <Icon :name="shown ? 'EyeOff' : 'Eye'" :size="22" />
                </button>
            </div>
            <p v-if="fields.password" id="password-error" class="ap-field-error" data-testid="field-error">{{ fields.password }}</p>

            <label class="ap-label" for="password2">Password again</label>
            <input
                id="password2"
                v-model="confirmation"
                class="ap-input"
                :type="shown ? 'text' : 'password'"
                autocomplete="new-password"
                minlength="8"
                required
                :aria-invalid="fields.password_confirmation ? 'true' : undefined"
                :aria-describedby="fields.password_confirmation ? 'password2-error' : undefined"
                @input="clear('password_confirmation')"
            />
            <p v-if="fields.password_confirmation" id="password2-error" class="ap-field-error" data-testid="field-error">
                {{ fields.password_confirmation }}
            </p>

            <p v-if="error" class="ap-error" role="alert">{{ error }}</p>
            <BaseButton class="ap-submit" type="submit" size="lg" block :busy="busy">Create account</BaseButton>
            <template v-if="googleEnabled">
                <p class="ap-or">or</p>
                <a class="ap-google" :href="GOOGLE_REDIRECT">Continue with Google</a>
            </template>
            <p class="ap-switch">Already playing? <RouterLink to="/login">Log in</RouterLink></p>
        </form>
        <LegalLinks />
    </main>
</template>

<style scoped>
@layer kit {
    .ap {
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        gap: 20px;
        width: 100%;
        min-height: 100dvh;
        padding: max(24px, env(safe-area-inset-top)) max(16px, env(safe-area-inset-right)) max(24px, env(safe-area-inset-bottom))
            max(16px, env(safe-area-inset-left));
        overflow-x: clip;
    }

    .ap-brand {
        margin: 0;
        color: var(--c-floodlight);
        font-size: var(--fs-28);
        text-align: center;
    }

    .ap-card {
        width: 100%;
        max-width: 440px;
        padding: 24px 20px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
        box-shadow: 0 18px 48px color-mix(in srgb, #000 55%, transparent);
    }

    .ap-title {
        margin: 0 0 8px;
        font-size: var(--fs-40);
    }

    .ap-sub {
        margin: 0 0 12px;
        color: var(--c-mute);
    }

    .ap-label {
        display: block;
        margin: 16px 0 6px;
        font-family: var(--font-display);
        font-size: var(--fs-20);
        font-weight: 800;
        font-style: italic;
        text-transform: uppercase;
        letter-spacing: 0.02em;
    }

    .ap-input {
        display: block;
        width: 100%;
        min-height: 52px;
        padding: 10px 14px;
        border: 2px solid var(--c-line);
        border-radius: var(--r-tile);
        background: var(--c-night);
        color: var(--c-chalk);
        font: 400 var(--fs-16) / 1.3 var(--font-text);
    }

    .ap-input:focus-visible {
        border-color: var(--c-floodlight);
    }

    .ap-input[aria-invalid='true'] {
        border-color: var(--c-red);
    }

    .ap-pass {
        position: relative;
    }

    .ap-pass .ap-input {
        padding-right: 56px;
    }

    .ap-eye {
        position: absolute;
        top: 2px;
        right: 2px;
        display: grid;
        place-items: center;
        width: 48px;
        height: 48px;
        margin: 0;
        padding: 0;
        border: 0;
        border-radius: var(--r-tile);
        background: transparent;
        color: var(--c-mute);
        cursor: pointer;
        touch-action: manipulation;
    }

    .ap-eye[aria-pressed='true'] {
        color: var(--c-floodlight);
    }

    .ap-field-error,
    .ap-error {
        margin: 6px 0 0;
        color: var(--c-red);
        font-size: var(--fs-14);
        font-weight: 600;
    }

    .ap-error {
        margin-top: 14px;
        padding: 10px 12px;
        border: 1px solid var(--c-red);
        border-radius: var(--r-chip);
        background: color-mix(in srgb, var(--c-red) 12%, transparent);
    }

    .ap-submit {
        margin-top: 18px;
    }

    .ap-switch,
    .ap-or {
        margin: 16px 0 0;
        color: var(--c-mute);
        text-align: center;
    }

    /* "Continue with Google": a link to the server route, drawn like the secondary button without its lip. */
    .ap-google {
        display: flex;
        align-items: center;
        justify-content: center;
        min-height: 52px;
        margin-top: 12px;
        padding: 10px 14px;
        border: 2px solid var(--c-line);
        border-radius: var(--r-tile);
        color: var(--c-chalk);
        font-family: var(--font-display);
        font-size: var(--fs-20);
        font-weight: 800;
        font-style: italic;
        text-transform: uppercase;
        letter-spacing: 0.02em;
        text-decoration: none;
        touch-action: manipulation;
    }

    .ap-switch a {
        display: inline-flex;
        align-items: center;
        min-height: 48px;
        padding: 0 4px;
        color: var(--c-floodlight);
        font-weight: 600;
    }

    @media (min-width: 640px) {
        .ap-card {
            padding: 32px 28px;
        }
    }
}
</style>
