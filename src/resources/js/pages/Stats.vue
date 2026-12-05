<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { api } from '../api';
import { OUTCOME_LABELS } from '../components/stats/outcome';
import RoundPoints from '../components/stats/RoundPoints.vue';
import StatsOverview from '../components/stats/StatsOverview.vue';
import { useAuth } from '../stores/auth';
import type { MeStats, MyGameRow, VersusRow } from '../types';
import BaseButton from '../ui/BaseButton.vue';
import Skeleton from '../ui/Skeleton.vue';

// Stats (/stats, inside the app shell): the overview, the latest battles and the solo games (finished matches, 10 a
// page). Each section loads, fails and retries on its own. A guest has no battles: no versus section, no battle blocks
// in the overview, and GET /api/me/versus (403 for a guest) is not read.

interface Paged<T> {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
}

const auth = useAuth();
const guest = computed(() => auth.user?.guest === true);

const date = (iso: string | null): string =>
    iso ? new Date(iso).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '';

const stats = ref<MeStats | null>(null);
const statsFailed = ref(false);

async function loadStats(): Promise<void> {
    statsFailed.value = false;
    try {
        stats.value = (await api.get<MeStats>('/me/stats')).data;
    } catch {
        statsFailed.value = true;
    }
}

// The first page of the battle history: its latest 10, the rest is on /versus/history.
const battles = ref<VersusRow[] | null>(null);
const battlesFailed = ref(false);

async function loadBattles(): Promise<void> {
    battlesFailed.value = false;
    try {
        battles.value = (await api.get<Paged<VersusRow>>('/me/versus', { params: { page: 1 } })).data.data;
    } catch {
        battlesFailed.value = true;
    }
}

const page = ref<Paged<MyGameRow> | null>(null);
const failed = ref(false);
const target = ref(1);

// Moving between pages keeps the current cards until the next page arrives; a failed load shows the retry block.
async function load(n = target.value): Promise<void> {
    failed.value = false;
    target.value = n;
    try {
        page.value = (await api.get<Paged<MyGameRow>>('/me/games', { params: { page: n } })).data;
    } catch {
        failed.value = true;
    }
}

onMounted(() => {
    void loadStats();
    if (!guest.value) void loadBattles();
    void load();
});
</script>

<template>
    <section class="stats" data-testid="stats-page">
        <h1 class="stats-title t-display">Stats</h1>

        <section class="stats-section" data-testid="stats-overview" aria-labelledby="stats-overview-h" :aria-busy="stats === null && !statsFailed ? 'true' : undefined">
            <h2 id="stats-overview-h" class="stats-h t-display">Overview</h2>

            <div v-if="statsFailed" class="stats-retry">
                <p class="stats-retry-text">Something went wrong</p>
                <BaseButton variant="secondary" icon="RotateCcw" @click="loadStats">Try again</BaseButton>
            </div>

            <div v-else-if="stats === null" class="stats-loading" data-testid="loading">
                <Skeleton v-for="i in 2" :key="i" shape="block" height="160px" />
            </div>

            <StatsOverview v-else :stats="stats" :guest="guest" />
        </section>

        <section v-if="!guest" class="stats-section" data-testid="versus-section" aria-labelledby="stats-versus-h" :aria-busy="battles === null && !battlesFailed ? 'true' : undefined">
            <div class="stats-head">
                <h2 id="stats-versus-h" class="stats-h t-display">Versus</h2>
                <RouterLink to="/versus/history" class="stats-all" data-testid="all-battles">All battles</RouterLink>
            </div>

            <div v-if="battlesFailed" class="stats-retry">
                <p class="stats-retry-text">Something went wrong</p>
                <BaseButton variant="secondary" icon="RotateCcw" @click="loadBattles">Try again</BaseButton>
            </div>

            <div v-else-if="battles === null" class="stats-loading" data-testid="loading">
                <Skeleton v-for="i in 2" :key="i" shape="block" height="136px" />
            </div>

            <p v-else-if="!battles.length" class="stats-empty">No battles yet.</p>

            <ol v-else class="stats-list">
                <li v-for="row in battles" :key="row.id" class="stats-battle" :data-outcome="row.outcome" data-testid="versus-row">
                    <RouterLink :to="`/versus/${row.id}`" class="stats-battle-link">
                        <span class="stats-battle-top">
                            <span class="stats-who">
                                <span class="stats-name" :title="row.opponent.name">{{ row.opponent.name }}</span>
                                <span class="stats-date">{{ date(row.finished_at) }}</span>
                            </span>
                            <span class="stats-battle-score t-number" data-testid="versus-score">{{ row.my_total }} - {{ row.opponent_total }}</span>
                            <span class="stats-outcome t-display" data-testid="versus-outcome">{{ OUTCOME_LABELS[row.outcome] }}</span>
                        </span>
                        <RoundPoints :rounds="row.rounds" :max="row.rounds_max" />
                    </RouterLink>
                </li>
            </ol>
        </section>

        <section class="stats-section" data-testid="solo-section" aria-labelledby="stats-solo-h" :aria-busy="page === null && !failed ? 'true' : undefined">
            <h2 id="stats-solo-h" class="stats-h t-display">Solo games</h2>

            <div v-if="failed" class="stats-retry">
                <p class="stats-retry-text">Something went wrong</p>
                <BaseButton variant="secondary" icon="RotateCcw" @click="load()">Try again</BaseButton>
            </div>

            <div v-else-if="page === null" class="stats-loading" data-testid="loading">
                <Skeleton v-for="i in 4" :key="i" shape="block" height="132px" />
            </div>

            <p v-else-if="!page.data.length" class="stats-empty">No finished games yet.</p>

            <template v-else>
                <ol class="stats-list">
                    <li v-for="g in page.data" :key="g.id" class="stats-card" data-testid="game-card">
                        <div class="stats-card-head">
                            <span class="stats-date">{{ date(g.finished_at) }}</span>
                            <span class="stats-score" data-testid="game-score"><b class="t-number">{{ g.score }}</b> / {{ g.max }}</span>
                        </div>
                        <RoundPoints :rounds="g.rounds" :max="g.rounds_max" />
                    </li>
                </ol>
                <div v-if="page.last_page > 1" class="stats-pager">
                    <BaseButton variant="secondary" :disabled="page.current_page <= 1" @click="load(page.current_page - 1)">Newer</BaseButton>
                    <BaseButton variant="secondary" :disabled="page.current_page >= page.last_page" @click="load(page.current_page + 1)">Older</BaseButton>
                </div>
            </template>
        </section>
    </section>
</template>

<style scoped>
@layer kit {
    .stats {
        display: grid;
        grid-template-columns: minmax(0, 1fr);
        align-content: start;
        gap: 28px;
        width: 100%;
        max-width: 640px;
        margin: 0 auto;
        padding: 20px 16px;
    }

    .stats-title {
        margin: 0;
        font-size: var(--fs-40);
        font-weight: 900;
    }

    .stats-section {
        display: grid;
        grid-template-columns: minmax(0, 1fr);
        gap: 12px;
    }

    .stats-h {
        margin: 0;
        font-size: var(--fs-28);
    }

    .stats-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
    }

    .stats-all {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 48px;
        min-height: 48px;
        padding: 0 4px;
        color: var(--c-floodlight);
        font-weight: 600;
    }

    .stats-empty {
        margin: 0;
        padding: 24px 16px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
        color: var(--c-mute);
        text-align: center;
    }

    .stats-retry {
        display: grid;
        justify-items: center;
        gap: 16px;
        padding: 32px 16px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
    }

    .stats-retry-text {
        margin: 0;
        font: 800 italic var(--fs-28) / 1.1 var(--font-display);
        text-transform: uppercase;
    }

    .stats-loading,
    .stats-list {
        display: grid;
        grid-template-columns: minmax(0, 1fr);
        gap: 12px;
        margin: 0;
        padding: 0;
        list-style: none;
    }

    .stats-card,
    .stats-battle {
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
    }

    .stats-card,
    .stats-battle-link {
        display: grid;
        grid-template-columns: minmax(0, 1fr);
        gap: 12px;
        padding: 14px 16px;
    }

    .stats-battle-link {
        border-radius: var(--r-card);
        color: inherit;
        text-decoration: none;
    }

    .stats-battle-top {
        display: grid;
        grid-template-columns: minmax(0, 1fr) auto auto;
        align-items: center;
        gap: 12px;
    }

    .stats-who {
        display: grid;
        min-width: 0;
    }

    .stats-name {
        overflow: hidden;
        font-weight: 600;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .stats-date {
        color: var(--c-mute);
        font-size: var(--fs-14);
    }

    .stats-battle-score {
        color: var(--c-you);
        font-size: var(--fs-28);
        white-space: nowrap;
    }

    .stats-outcome {
        min-width: 4.5em;
        font-size: var(--fs-20);
        text-align: right;
    }

    .stats-battle[data-outcome='win'] .stats-outcome {
        color: var(--c-turf);
    }

    .stats-battle[data-outcome='loss'] .stats-outcome,
    .stats-battle[data-outcome='forfeit'] .stats-outcome {
        color: var(--c-red);
    }

    .stats-battle[data-outcome='draw'] .stats-outcome,
    .stats-battle[data-outcome='abandoned'] .stats-outcome {
        color: var(--c-mute);
    }

    .stats-card-head {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        gap: 12px;
    }

    .stats-score {
        color: var(--c-mute);
        font-size: var(--fs-14);
        white-space: nowrap;
    }

    .stats-score b {
        color: var(--c-you);
        font-size: var(--fs-28);
    }

    .stats-pager {
        display: flex;
        justify-content: space-between;
        gap: 12px;
    }
}
</style>
