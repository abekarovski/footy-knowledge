<script setup lang="ts">
import { onMounted, ref, useId, watch } from 'vue';
import { useRouter } from 'vue-router';
import { api } from '../api';
import { push } from '../composables/toasts';
import { useAuth } from '../stores/auth';
import { useVersus } from '../stores/versus';
import type { VersusStats } from '../types';
import BaseButton from '../ui/BaseButton.vue';

// Versus (/versus, inside the app shell): the player's own ID with Copy, the form that challenges a player by email or
// player ID, the player's battle stats and the way to the history. A refusal of the challenge (the server's message)
// shows under the field. The invite itself shows in the banner of the shell (waiting state with Cancel); a battle in
// progress sends the player on to /versus/play.

const auth = useAuth();
const versus = useVersus();
const router = useRouter();
const ids = { field: useId(), error: useId(), stats: useId() };

const target = ref('');
const error = ref('');
const sending = ref(false);
const stats = ref<VersusStats | null>(null);
const statsFailed = ref(false);

watch(
    () => versus.duel?.status === 'active',
    (active) => {
        if (active) void router.replace('/versus/play');
    },
    { immediate: true },
);

async function loadStats(): Promise<void> {
    statsFailed.value = false;
    try {
        stats.value = (await api.get<VersusStats>('/me/versus/stats')).data;
    } catch {
        statsFailed.value = true;
    }
}

onMounted(loadStats);

async function copyId(): Promise<void> {
    try {
        await navigator.clipboard.writeText(String(auth.user?.id ?? ''));
        push('Player ID copied.', 'success');
    } catch {
        push('Could not copy. Select the number and copy it.', 'error');
    }
}

async function challenge(): Promise<void> {
    const player = target.value.trim();
    if (sending.value) return;
    if (player === '') {
        error.value = 'Enter an email or a player ID.';
        return;
    }
    sending.value = true;
    error.value = '';
    const result = await versus.challenge(player);
    sending.value = false;
    if (result.ok) target.value = '';
    else error.value = result.message;
}

const dash = (value: number | undefined): string => (value === undefined ? '-' : String(value));
</script>

<template>
    <section class="vs">
        <h1 class="vs-title t-display">Versus</h1>

        <section class="vs-card" aria-labelledby="vs-id-h">
            <h2 id="vs-id-h" class="vs-h t-display">Your player ID</h2>
            <p class="vs-text">Share it, or your email, so a friend can challenge you.</p>
            <div class="vs-id">
                <span class="vs-id-value t-number" data-testid="player-id">{{ auth.user?.id }}</span>
                <BaseButton variant="secondary" data-testid="player-id-copy" @click="copyId">Copy</BaseButton>
            </div>
        </section>

        <form class="vs-card" novalidate aria-labelledby="vs-challenge-h" @submit.prevent="challenge">
            <h2 id="vs-challenge-h" class="vs-h t-display">Challenge a player</h2>
            <p class="vs-text">Five games, the same puzzles for both of you. They have 15 seconds to answer.</p>
            <div>
                <label :for="ids.field" class="vs-label">Email or player ID</label>
                <input
                    :id="ids.field"
                    v-model="target"
                    class="vs-input"
                    type="text"
                    autocomplete="off"
                    autocapitalize="off"
                    spellcheck="false"
                    :aria-invalid="error ? 'true' : undefined"
                    :aria-describedby="error ? ids.error : undefined"
                    @input="error = ''"
                />
                <p v-if="error" :id="ids.error" class="vs-error" role="alert" data-testid="challenge-error">{{ error }}</p>
            </div>
            <BaseButton type="submit" :busy="sending">Challenge</BaseButton>
        </form>

        <section class="vs-card" :aria-labelledby="ids.stats">
            <div class="vs-head">
                <h2 :id="ids.stats" class="vs-h t-display">Your battles</h2>
                <RouterLink to="/versus/history" class="vs-link">History</RouterLink>
            </div>
            <dl class="vs-stats" data-testid="versus-stats">
                <div data-testid="versus-stat-played">
                    <dt>Played</dt>
                    <dd class="t-number">{{ dash(stats?.played) }}</dd>
                </div>
                <div data-testid="versus-stat-won">
                    <dt>Won</dt>
                    <dd class="t-number">{{ dash(stats?.won) }}</dd>
                </div>
                <div data-testid="versus-stat-drawn">
                    <dt>Drawn</dt>
                    <dd class="t-number">{{ dash(stats?.drawn) }}</dd>
                </div>
                <div data-testid="versus-stat-lost">
                    <dt>Lost</dt>
                    <dd class="t-number">{{ dash(stats?.lost) }}</dd>
                </div>
                <div data-testid="versus-stat-points">
                    <dt>Points</dt>
                    <dd class="t-number">{{ dash(stats?.points) }}</dd>
                </div>
            </dl>
            <p v-if="statsFailed" class="vs-text">
                Could not load your stats. <button type="button" class="vs-retry" @click="loadStats">Try again</button>
            </p>
        </section>
    </section>
</template>

<style scoped>
@layer kit {
    .vs {
        display: grid;
        align-content: start;
        gap: 16px;
        width: 100%;
        max-width: 640px;
        margin: 0 auto;
        padding: 20px 16px;
    }

    .vs-title {
        margin: 0;
        font-size: var(--fs-40);
        font-weight: 900;
    }

    .vs-card {
        display: grid;
        gap: 12px;
        padding: 14px 16px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
    }

    .vs-h {
        margin: 0;
        font-size: var(--fs-20);
    }

    .vs-text {
        margin: 0;
        color: var(--c-mute);
    }

    .vs-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
    }

    .vs-link {
        display: inline-flex;
        align-items: center;
        min-width: 48px;
        min-height: 48px;
        color: var(--c-floodlight);
        font-weight: 600;
    }

    .vs-id {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
    }

    .vs-id-value {
        color: var(--c-you);
        font-size: var(--fs-40);
    }

    /* The input and error rules repeat those of pages/account/AccountField.vue on purpose: identical CSS text gzips to
       almost nothing (budget.spec.ts). */
    .vs-label {
        display: block;
        margin: 0 0 6px;
        color: var(--c-mute);
        font: 600 var(--fs-14) / 1.3 var(--font-text);
    }

    .vs-input {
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

    .vs-input[aria-invalid='true'] {
        border-color: var(--c-red);
    }

    .vs-error {
        margin: 6px 0 0;
        color: var(--c-red);
        font-size: var(--fs-14);
        font-weight: 600;
    }

    .vs-stats {
        display: grid;
        grid-template-columns: repeat(5, minmax(0, 1fr));
        gap: 8px;
        margin: 0;
        text-align: center;
    }

    .vs-stats dt {
        color: var(--c-mute);
        font-size: var(--fs-12);
        text-transform: uppercase;
    }

    .vs-stats dd {
        margin: 0;
        font-size: var(--fs-28);
    }

    .vs-retry {
        min-height: 48px;
        padding: 0 8px;
        border: 0;
        background: transparent;
        color: var(--c-floodlight);
        font: inherit;
        font-weight: 600;
        cursor: pointer;
    }
}
</style>
