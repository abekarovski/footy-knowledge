<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { api } from '../api';
import type { VersusOutcome, VersusRow } from '../types';
import BaseButton from '../ui/BaseButton.vue';
import Skeleton from '../ui/Skeleton.vue';

// The player's past battles (/versus/history), newest first, 10 a page: the opponent, both totals, the outcome and the
// date; a row opens the battle (/versus/:id) with both players' score per round. An abandoned battle is listed too.

interface Page {
    data: VersusRow[];
    current_page: number;
    last_page: number;
    total: number;
}

const LABELS: Record<VersusOutcome, string> = { win: 'Win', loss: 'Loss', draw: 'Draw', forfeit: 'Forfeit', abandoned: 'Abandoned' };

const page = ref<Page | null>(null);
const failed = ref(false);
const target = ref(1);
const date = (iso: string | null): string =>
    iso ? new Date(iso).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '';

// Moving between pages keeps the current rows until the next page arrives; a failed load shows the retry block.
async function load(n = target.value): Promise<void> {
    failed.value = false;
    target.value = n;
    try {
        page.value = (await api.get<Page>('/me/versus', { params: { page: n } })).data;
    } catch {
        failed.value = true;
    }
}

onMounted(() => load());
</script>

<template>
    <section class="vh" data-testid="versus-history" :aria-busy="page === null && !failed ? 'true' : undefined">
        <h1 class="vh-title t-display">Battles</h1>
        <RouterLink to="/versus" class="vh-back">Challenge a player</RouterLink>

        <div v-if="failed" class="vh-retry">
            <p class="vh-retry-text">Something went wrong</p>
            <BaseButton variant="secondary" icon="RotateCcw" @click="load()">Try again</BaseButton>
        </div>

        <div v-else-if="page === null" class="vh-loading" data-testid="loading">
            <Skeleton v-for="i in 4" :key="i" shape="block" height="76px" />
        </div>

        <p v-else-if="!page.data.length" class="vh-empty">No battles yet.</p>

        <template v-else>
            <ol class="vh-list">
                <li v-for="row in page.data" :key="row.id" class="vh-row" :data-outcome="row.outcome" data-testid="versus-row">
                    <RouterLink :to="`/versus/${row.id}`" class="vh-link">
                        <span class="vh-who">
                            <span class="vh-name" :title="row.opponent.name">{{ row.opponent.name }}</span>
                            <span class="vh-date">{{ date(row.finished_at) }}</span>
                        </span>
                        <span class="vh-score t-number" data-testid="versus-score">{{ row.my_total }} - {{ row.opponent_total }}</span>
                        <span class="vh-outcome t-display" data-testid="versus-outcome">{{ LABELS[row.outcome] }}</span>
                    </RouterLink>
                </li>
            </ol>
            <div v-if="page.last_page > 1" class="vh-pager">
                <BaseButton variant="secondary" :disabled="page.current_page <= 1" @click="load(page.current_page - 1)">Newer</BaseButton>
                <BaseButton variant="secondary" :disabled="page.current_page >= page.last_page" @click="load(page.current_page + 1)">Older</BaseButton>
            </div>
        </template>
    </section>
</template>

<style scoped>
@layer kit {
    .vh {
        display: grid;
        align-content: start;
        gap: 16px;
        width: 100%;
        max-width: 640px;
        margin: 0 auto;
        padding: 20px 16px;
    }

    .vh-title {
        margin: 0;
        font-size: var(--fs-40);
        font-weight: 900;
    }

    .vh-back {
        display: inline-flex;
        align-items: center;
        justify-self: start;
        min-height: 48px;
        color: var(--c-floodlight);
        font-weight: 600;
    }

    .vh-empty {
        margin: 0;
        padding: 24px 16px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
        color: var(--c-mute);
        text-align: center;
    }

    .vh-retry {
        display: grid;
        justify-items: center;
        gap: 16px;
        padding: 32px 16px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
    }

    .vh-retry-text {
        margin: 0;
        font: 800 italic var(--fs-28) / 1.1 var(--font-display);
        text-transform: uppercase;
    }

    .vh-loading,
    .vh-list {
        display: grid;
        gap: 12px;
        margin: 0;
        padding: 0;
        list-style: none;
    }

    .vh-row {
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
    }

    .vh-link {
        display: grid;
        grid-template-columns: minmax(0, 1fr) auto auto;
        align-items: center;
        gap: 12px;
        min-height: 64px;
        padding: 10px 16px;
        color: inherit;
        text-decoration: none;
    }

    .vh-who {
        display: grid;
        min-width: 0;
    }

    .vh-name {
        overflow: hidden;
        font-weight: 600;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .vh-date {
        color: var(--c-mute);
        font-size: var(--fs-14);
    }

    .vh-score {
        color: var(--c-you);
        font-size: var(--fs-28);
        white-space: nowrap;
    }

    .vh-outcome {
        min-width: 4.5em;
        font-size: var(--fs-20);
        text-align: right;
    }

    .vh-row[data-outcome='win'] .vh-outcome {
        color: var(--c-turf);
    }

    .vh-row[data-outcome='loss'] .vh-outcome,
    .vh-row[data-outcome='forfeit'] .vh-outcome {
        color: var(--c-red);
    }

    .vh-row[data-outcome='draw'] .vh-outcome,
    .vh-row[data-outcome='abandoned'] .vh-outcome {
        color: var(--c-mute);
    }

    .vh-pager {
        display: flex;
        justify-content: space-between;
        gap: 12px;
    }
}
</style>
