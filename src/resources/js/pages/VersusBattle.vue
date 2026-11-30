<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { api, errorMessage } from '../api';
import VersusResult from '../components/games/versus-result/VersusResult.vue';
import type { DuelState } from '../types';
import BaseButton from '../ui/BaseButton.vue';
import Skeleton from '../ui/Skeleton.vue';

// One battle from the history (/versus/:id): the result of a finished battle, with both players' score per round and no
// Rematch. Only the two players can open it; anyone else (and an unknown id) gets the server's refusal here.

const props = defineProps<{ id: number }>();

const duel = ref<DuelState | null>(null);
const offset = ref(0);
const failed = ref('');

async function load(): Promise<void> {
    failed.value = '';
    try {
        const state = (await api.get<DuelState>(`/versus/duels/${props.id}`)).data;
        offset.value = typeof state.now === 'number' ? state.now - Date.now() : 0;
        duel.value = state;
    } catch (e) {
        failed.value = errorMessage(e, 'Could not load this battle.');
    }
}

onMounted(load);
</script>

<template>
    <section class="vb">
        <RouterLink to="/versus/history" class="vb-back">Battle history</RouterLink>

        <div v-if="failed" class="vb-retry">
            <p class="vb-retry-text" role="alert">{{ failed }}</p>
            <BaseButton variant="secondary" icon="RotateCcw" @click="load">Try again</BaseButton>
        </div>
        <div v-else-if="!duel" class="vb-loading" data-testid="loading" aria-busy="true">
            <Skeleton shape="block" height="64px" />
            <Skeleton shape="block" height="120px" />
            <Skeleton shape="block" height="220px" />
        </div>
        <VersusResult v-else :duel="duel" :offset="offset" :rematch="false" />
    </section>
</template>

<style scoped>
@layer kit {
    .vb {
        display: grid;
        align-content: start;
        gap: 8px;
        width: 100%;
        max-width: 640px;
        margin: 0 auto;
        padding: 12px 0;
    }

    .vb-back {
        display: inline-flex;
        align-items: center;
        min-height: 48px;
        padding: 0 16px;
        color: var(--c-floodlight);
        font-weight: 600;
    }

    .vb-loading {
        display: grid;
        gap: 12px;
        padding: 0 16px;
    }

    .vb-retry {
        display: grid;
        justify-items: center;
        gap: 16px;
        margin: 0 16px;
        padding: 32px 16px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
    }

    .vb-retry-text {
        margin: 0;
        font: 800 italic var(--fs-28) / 1.1 var(--font-display);
        text-transform: uppercase;
    }
}
</style>
