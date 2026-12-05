<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { api } from '../api';
import { GAMES } from '../stores/game';
import type { MeStats, RoundKey, ScoreBucket } from '../types';
import AssociationsGlyph from '../components/games/associations/Glyph.vue';
import ConnectionsGlyph from '../components/games/connections/Glyph.vue';
import LongestWordGlyph from '../components/games/longest-word/Glyph.vue';
import QuickfireGlyph from '../components/games/quickfire/Glyph.vue';
import StepByStepGlyph from '../components/games/step-by-step/Glyph.vue';
import BaseButton from '../ui/BaseButton.vue';
import Skeleton from '../ui/Skeleton.vue';
import type { Component } from 'vue';

interface Item {
    id: number;
    score: number;
    max: number;
    finished_at: string | null;
    rounds: Partial<Record<RoundKey, number>>;
    rounds_max: Record<RoundKey, number>;
}
interface Page {
    data: Item[];
    current_page: number;
    last_page: number;
    total: number;
}

const KIT: Record<RoundKey, { colour: string; glyph: Component }> = {
    longest_word: { colour: 'var(--kit-longest-word)', glyph: LongestWordGlyph },
    connections: { colour: 'var(--kit-connections)', glyph: ConnectionsGlyph },
    quickfire: { colour: 'var(--kit-quickfire)', glyph: QuickfireGlyph },
    steps: { colour: 'var(--kit-steps)', glyph: StepByStepGlyph },
    associations: { colour: 'var(--kit-associations)', glyph: AssociationsGlyph },
};

const page = ref<Page | null>(null);
const failed = ref(false);
const target = ref(1);
// A bar is full at the most its round could score in that game (rounds_max): a Connections round of ten pairs scores
// more than one of eight.
const bar = (g: Item, key: RoundKey) => Math.min(1, Math.max(0, (g.rounds[key] ?? 0) / g.rounds_max[key]));
const order: RoundKey[] = ['longest_word', 'connections', 'quickfire', 'steps', 'associations'];
const title = (key: RoundKey) => GAMES.find((g) => g.key === key)?.title ?? key;
const date = (iso: string | null) =>
    iso ? new Date(iso).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '';

// "Your stats": read once beside the list. Without an answer the section is simply not there.
const stats = ref<MeStats | null>(null);
const accuracy = (value: number | null): string => (value === null ? 'No guesses yet' : `${value.toFixed(1)} %`);
const range = (b: ScoreBucket): string => (b.from === b.to ? `${b.from}` : `${b.from} to ${b.to}`);
const histLabel = computed(() => `Match scores. ${(stats.value?.histogram ?? []).map((b) => `${range(b)}: ${b.count}`).join(', ')}`);
// The fullest bucket is 60 of the chart's 64 high; an empty one stays a 1 high line.
const bars = computed(() => {
    const buckets = stats.value?.histogram ?? [];
    const most = Math.max(...buckets.map((b) => b.count));
    return buckets.map((b) => ({ ...b, height: b.count === 0 ? 1 : Math.max(2, Math.round((b.count / most) * 60)) }));
});

async function loadStats(): Promise<void> {
    try {
        stats.value = (await api.get<MeStats>('/me/stats')).data;
    } catch {
        // No section and no error text: the list of games is the page.
    }
}

// Moving between pages keeps the current cards until the next page arrives; a failed load shows the retry block.
async function load(n = target.value): Promise<void> {
    failed.value = false;
    target.value = n;
    try {
        page.value = (await api.get<Page>('/me/games', { params: { page: n } })).data;
    } catch {
        failed.value = true;
    }
}

function retry(): void {
    if (stats.value === null) void loadStats();
    void load();
}

onMounted(() => {
    void loadStats();
    void load();
});
</script>

<template>
    <section class="hist" :aria-busy="page === null && !failed ? 'true' : undefined">
        <h1 class="hist-title t-display">My games</h1>

        <section v-if="stats" class="hist-stats" data-testid="my-stats" aria-labelledby="hist-stats-title">
            <h2 id="hist-stats-title" class="hist-stats-title t-display">Your stats</h2>
            <p v-if="stats.percentile !== null" class="hist-percentile" data-testid="my-percentile">Better than {{ stats.percentile }} % of players</p>
            <ul class="hist-games">
                <li v-for="key in order" :key="key" class="hist-game" :style="{ '--kit': KIT[key].colour }" :data-testid="`game-stat-${key}`">
                    <component :is="KIT[key].glyph" :size="20" class="hist-glyph hist-game-glyph" />
                    <span class="hist-game-title">{{ title(key) }}</span>
                    <span class="hist-game-played" data-testid="game-stat-played">{{ stats.per_game[key].played }} played</span>
                    <span class="hist-game-accuracy" :class="{ 'is-none': stats.per_game[key].accuracy === null }" data-testid="game-stat-accuracy">{{
                        accuracy(stats.per_game[key].accuracy)
                    }}</span>
                </li>
            </ul>
            <h3 class="hist-scores-title t-display">Match scores</h3>
            <svg
                class="hist-chart"
                role="img"
                data-testid="my-histogram"
                :aria-label="histLabel"
                :viewBox="`0 0 ${bars.length * 10} 64`"
                preserveAspectRatio="none"
            >
                <rect
                    v-for="(b, i) in bars"
                    :key="b.from"
                    data-testid="hist-bucket"
                    :class="{ 'is-empty': !b.count }"
                    :x="i * 10 + 1"
                    :y="64 - b.height"
                    width="8"
                    :height="b.height"
                />
            </svg>
            <p class="hist-axis" aria-hidden="true">
                <span>{{ stats.histogram[0]?.from }}</span>
                <span>{{ stats.histogram[stats.histogram.length - 1]?.to }}</span>
            </p>
        </section>

        <div v-if="failed" class="hist-retry">
            <p class="hist-retry-text">Something went wrong</p>
            <BaseButton variant="secondary" icon="RotateCcw" @click="retry()">Try again</BaseButton>
        </div>

        <div v-else-if="page === null" class="hist-loading" data-testid="loading">
            <Skeleton v-for="i in 4" :key="i" shape="block" height="132px" />
        </div>

        <p v-else-if="!page.data.length" class="hist-empty">No finished games yet.</p>

        <template v-else>
            <ol class="hist-list">
                <li v-for="g in page.data" :key="g.id" class="hist-card" data-testid="game-card">
                    <div class="hist-head">
                        <span class="hist-date">{{ date(g.finished_at) }}</span>
                        <span class="hist-score" data-testid="game-score"><b class="t-number">{{ g.score }}</b> / {{ g.max }}</span>
                    </div>
                    <div class="hist-bars" aria-hidden="true">
                        <div
                            v-for="key in order"
                            :key="key"
                            class="hist-bar"
                            data-testid="round-bar"
                            :style="{ '--kit': KIT[key].colour, '--fill': bar(g, key) }"
                        >
                            <component :is="KIT[key].glyph" :size="20" class="hist-glyph" />
                            <span class="hist-track"><span class="hist-fill" /></span>
                        </div>
                    </div>
                    <ul class="sr-only">
                        <li v-for="key in order" :key="key">{{ title(key) }}: {{ g.rounds[key] ?? 0 }} of {{ g.rounds_max[key] }}</li>
                    </ul>
                </li>
            </ol>
            <div v-if="page.last_page > 1" class="hist-pager">
                <BaseButton variant="secondary" :disabled="page.current_page <= 1" @click="load(page.current_page - 1)">Newer</BaseButton>
                <BaseButton variant="secondary" :disabled="page.current_page >= page.last_page" @click="load(page.current_page + 1)">Older</BaseButton>
            </div>
        </template>
    </section>
</template>

<style scoped>
@layer kit {
    .hist {
        display: grid;
        align-content: start;
        gap: 20px;
        width: 100%;
        max-width: 640px;
        margin: 0 auto;
        padding: 20px 16px;
    }

    .hist-title {
        margin: 0;
        font-size: var(--fs-40);
        font-weight: 900;
    }

    .hist-empty {
        margin: 0;
        padding: 24px 16px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
        color: var(--c-mute);
        text-align: center;
    }

    .hist-retry {
        display: grid;
        justify-items: center;
        gap: 16px;
        padding: 32px 16px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
    }

    .hist-retry-text {
        margin: 0;
        font: 800 italic var(--fs-28) / 1.1 var(--font-display);
        text-transform: uppercase;
    }

    .hist-loading,
    .hist-list {
        display: grid;
        gap: 12px;
        margin: 0;
        padding: 0;
        list-style: none;
    }

    .hist-card {
        display: grid;
        gap: 12px;
        padding: 14px 16px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
    }

    .hist-stats {
        display: grid;
        grid-template-columns: minmax(0, 1fr);
        gap: 12px;
        padding: 14px 16px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
    }

    .hist-stats-title {
        margin: 0;
        font-size: var(--fs-28);
    }

    .hist-percentile {
        margin: 0;
        color: var(--c-you);
        font-weight: 600;
    }

    .hist-games {
        margin: 0;
        padding: 0;
        list-style: none;
    }

    /* Plays under the title, accuracy beside both: four texts side by side do not fit a 360 px phone. */
    .hist-game {
        display: grid;
        grid-template-columns: 20px minmax(0, 1fr) auto;
        grid-template-areas:
            'glyph title accuracy'
            'glyph played accuracy';
        align-content: center;
        align-items: center;
        column-gap: 12px;
        min-height: 48px;
        padding: 4px 0;
        border-top: 1px solid var(--c-line);
        font-size: var(--fs-14);
        line-height: 1.4;
        white-space: nowrap;
    }

    .hist-game-glyph {
        grid-area: glyph;
        color: var(--kit);
    }

    .hist-game-title {
        grid-area: title;
        font-weight: 600;
    }

    .hist-game-played {
        grid-area: played;
    }

    .hist-game-accuracy {
        grid-area: accuracy;
        text-align: right;
    }

    .hist-game-played,
    .hist-game-accuracy {
        font-variant-numeric: tabular-nums;
    }

    .hist-game-played,
    .hist-game-accuracy.is-none {
        color: var(--c-mute);
    }

    .hist-scores-title {
        margin: 0;
        font-size: var(--fs-20);
    }

    .hist-chart {
        display: block;
        width: 100%;
        height: 64px;
    }

    .hist-chart rect {
        fill: var(--c-you);
    }

    .hist-chart rect.is-empty {
        fill: var(--c-line);
    }

    .hist-axis {
        display: flex;
        justify-content: space-between;
        margin: -6px 0 0;
        color: var(--c-mute);
        font-size: var(--fs-12);
        font-variant-numeric: tabular-nums;
    }

    .hist-head {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        gap: 12px;
    }

    .hist-date {
        color: var(--c-mute);
        font-size: var(--fs-14);
    }

    .hist-score {
        color: var(--c-mute);
        font-size: var(--fs-14);
        white-space: nowrap;
    }

    .hist-score b {
        color: var(--c-you);
        font-size: var(--fs-28);
    }

    /* Five bars side by side, one per round in play order. The fill's length is a transform, never a width. */
    .hist-bars {
        display: grid;
        grid-template-columns: repeat(5, minmax(0, 1fr));
        gap: 10px;
    }

    .hist-bar {
        display: grid;
        gap: 6px;
        color: var(--kit);
    }

    .hist-glyph {
        justify-self: start;
    }

    .hist-track {
        display: block;
        overflow: hidden;
        height: 10px;
        border-radius: 5px;
        background: color-mix(in srgb, var(--kit) 18%, var(--c-night));
    }

    .hist-fill {
        display: block;
        width: 100%;
        height: 100%;
        border-radius: 5px;
        background: var(--kit);
        transform: scaleX(var(--fill));
        transform-origin: left center;
    }

    .hist-pager {
        display: flex;
        justify-content: space-between;
        gap: 12px;
    }
}
</style>
