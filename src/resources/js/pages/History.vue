<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { api } from '../api';
import { GAMES } from '../stores/game';
import type { RoundKey } from '../types';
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
}
interface Page {
    data: Item[];
    current_page: number;
    last_page: number;
    total: number;
}

// The most a round can score (a bar's full length). /api/me/games gives only the total's max, so these mirror
// Round::max() per game from config/game.php: 12 letters x 2, 10 pairs x 2, 10 questions x 10, the first step's 20,
// the final's 10 plus 4 columns x 5. They sum to the 194 the API reports.
const ROUND_MAX: Record<RoundKey, number> = { longest_word: 24, connections: 20, quickfire: 100, steps: 20, associations: 30 };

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
const bar = (g: Item, key: RoundKey) => Math.min(1, Math.max(0, (g.rounds[key] ?? 0) / ROUND_MAX[key]));
const order = Object.keys(ROUND_MAX) as RoundKey[];
const title = (key: RoundKey) => GAMES.find((g) => g.key === key)?.title ?? key;
const date = (iso: string | null) =>
    iso ? new Date(iso).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '';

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

onMounted(() => load());
</script>

<template>
    <section class="hist" :aria-busy="page === null && !failed ? 'true' : undefined">
        <h1 class="hist-title t-display">My games</h1>

        <div v-if="failed" class="hist-retry">
            <p class="hist-retry-text">Something went wrong</p>
            <BaseButton variant="secondary" icon="RotateCcw" @click="load()">Try again</BaseButton>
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
                        <li v-for="key in order" :key="key">{{ title(key) }}: {{ g.rounds[key] ?? 0 }} of {{ ROUND_MAX[key] }}</li>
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
        min-width: 0;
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
        min-width: 0;
        padding: 14px 16px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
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
        min-width: 0;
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
