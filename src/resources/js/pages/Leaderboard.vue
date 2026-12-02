<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { api } from '../api';
import { registry } from '../components/games/registry';
import type { LeaderRow, RoundKey } from '../types';
import BaseButton from '../ui/BaseButton.vue';
import Chip from '../ui/Chip.vue';
import Icon from '../ui/Icon.vue';
import Skeleton from '../ui/Skeleton.vue';

// The match leaderboard (/leaderboard), or with `game` the leaderboard of that game's single plays
// (/games/:key/leaderboard).
const props = defineProps<{ game?: RoundKey }>();

const rows = ref<LeaderRow[] | null>(null);
const failed = ref(false);
const date = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }) : '');
const title = computed(() => (props.game ? `${registry[props.game].title} leaderboard` : 'Leaderboard'));

// Ranks 1 to 3 stand on the podium (kept in rank order in the DOM; the CSS puts first place in the middle), the rest
// are rows.
const podium = computed(() => (rows.value ?? []).slice(0, 3));
const rest = computed(() => (rows.value ?? []).slice(3));

// Only the newest request writes: vue-router keeps this page's instance between /leaderboard and
// /games/:key/leaderboard and between two games, so the board reloads whenever the game changes, not only on mount.
let loads = 0;

async function load(): Promise<void> {
    const mine = ++loads;
    failed.value = false;
    rows.value = null;
    const url = props.game ? `/single-games/${props.game}/leaderboard` : '/leaderboard';
    try {
        const data = (await api.get<{ data: LeaderRow[] }>(url)).data.data;
        if (mine === loads) rows.value = data;
    } catch {
        if (mine === loads) failed.value = true;
    }
}

watch(() => props.game, load, { immediate: true });
</script>

<template>
    <section class="lb" :aria-busy="rows === null && !failed ? 'true' : undefined">
        <RouterLink v-if="game" :to="`/games/${game}`" class="lb-back">
            <Icon name="ChevronLeft" :size="20" />
            <span>{{ registry[game].title }}</span>
        </RouterLink>
        <h1 class="lb-title t-display">{{ title }}</h1>

        <div v-if="failed" class="lb-retry">
            <p class="lb-retry-text">Something went wrong</p>
            <BaseButton variant="secondary" icon="RotateCcw" @click="load">Try again</BaseButton>
        </div>

        <div v-else-if="rows === null" class="lb-loading" data-testid="loading">
            <div class="lb-loading-podium">
                <Skeleton shape="block" height="150px" />
                <Skeleton shape="block" height="190px" />
                <Skeleton shape="block" height="120px" />
            </div>
            <Skeleton v-for="i in 4" :key="i" shape="block" height="56px" />
        </div>

        <p v-else-if="!rows.length" class="lb-empty">No finished games yet. Be the first.</p>

        <template v-else>
            <ol class="lb-podium">
                <li
                    v-for="r in podium"
                    :key="r.game_id"
                    class="lb-place"
                    :class="{ 'lb-place--me': r.is_me }"
                    :data-rank="r.rank"
                    data-testid="podium-place"
                >
                    <div class="lb-entry" data-testid="leaderboard-row">
                        <span class="lb-medal t-number">{{ r.rank }}</span>
                        <span class="lb-name" :title="r.name">{{ r.name }}</span>
                        <Chip v-if="r.is_me" variant="you" data-testid="you-chip">You</Chip>
                        <span class="lb-score" data-testid="leaderboard-score"><b class="t-number">{{ r.score }}</b> / {{ r.max }}</span>
                        <span class="lb-date">{{ date(r.finished_at) }}</span>
                    </div>
                </li>
            </ol>

            <ol v-if="rest.length" class="lb-rows" :start="4">
                <li v-for="r in rest" :key="r.game_id" class="lb-row" :class="{ 'lb-row--me': r.is_me }" data-testid="leaderboard-row">
                    <span class="lb-rank t-number">{{ r.rank }}</span>
                    <span class="lb-who">
                        <span class="lb-name" :title="r.name">{{ r.name }}</span>
                        <span class="lb-date">{{ date(r.finished_at) }}</span>
                    </span>
                    <Chip v-if="r.is_me" variant="you" data-testid="you-chip">You</Chip>
                    <span class="lb-score" data-testid="leaderboard-score"><b class="t-number">{{ r.score }}</b> / {{ r.max }}</span>
                </li>
            </ol>
        </template>
    </section>
</template>

<style scoped>
@layer kit {
    .lb {
        display: grid;
        align-content: start;
        gap: 20px;
        width: 100%;
        max-width: 640px;
        margin: 0 auto;
        padding: 20px 16px;
    }

    .lb-back {
        display: inline-flex;
        align-items: center;
        justify-self: start;
        gap: 4px;
        min-height: 48px;
        margin: 0 0 -12px;
        padding: 0 8px 0 0;
        color: var(--c-you);
        font-weight: 600;
        text-decoration: none;
    }

    .lb-title {
        margin: 0;
        font-size: var(--fs-40);
        font-weight: 900;
    }

    .lb-empty {
        margin: 0;
        padding: 24px 16px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
        color: var(--c-mute);
        text-align: center;
    }

    .lb-retry {
        display: grid;
        justify-items: center;
        gap: 16px;
        padding: 32px 16px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
    }

    .lb-retry-text {
        margin: 0;
        font: 800 italic var(--fs-28) / 1.1 var(--font-display);
        text-transform: uppercase;
    }

    .lb-loading {
        display: grid;
        gap: 12px;
    }

    .lb-loading-podium {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        align-items: end;
        gap: 8px;
    }

    .lb-loading-podium > :nth-child(1) {
        order: 2;
    }

    .lb-loading-podium > :nth-child(2) {
        order: 1;
    }

    .lb-loading-podium > :nth-child(3) {
        order: 3;
    }

    /* Podium: three columns, first place in the middle and the tallest. DOM order stays rank order. */
    .lb-podium {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        align-items: end;
        gap: 8px;
        margin: 0;
        padding: 0;
        list-style: none;
    }

    .lb-place {
        display: flex;
    }

    .lb-place[data-rank='1'] {
        order: 2;
        --lb-h: 188px;
        --lb-c: var(--c-floodlight);
    }

    .lb-place[data-rank='2'] {
        order: 1;
        --lb-h: 156px;
        --lb-c: var(--c-chalk);
    }

    .lb-place[data-rank='3'] {
        order: 3;
        --lb-h: 132px;
        --lb-c: var(--kit-longest-word);
    }

    .lb-entry {
        display: flex;
        flex: 1;
        flex-direction: column;
        align-items: center;
        justify-content: flex-start;
        gap: 6px;
        min-height: var(--lb-h);
        padding: 12px 6px;
        border: 1px solid var(--c-line);
        border-top: 4px solid var(--lb-c);
        border-radius: var(--r-tile);
        background: var(--c-night-2);
        text-align: center;
    }

    .lb-place--me .lb-entry {
        border-color: var(--c-you);
        border-top-color: var(--lb-c);
        box-shadow: inset 0 0 0 1px var(--c-you);
    }

    .lb-medal {
        display: grid;
        place-items: center;
        width: 36px;
        height: 36px;
        border-radius: 50%;
        background: var(--lb-c);
        color: var(--c-night);
        font-size: var(--fs-20);
    }

    .lb-name {
        max-width: 100%;
        overflow-wrap: anywhere;
        font-weight: 600;
        line-height: 1.2;
    }

    .lb-entry .lb-name {
        display: -webkit-box;
        overflow: hidden;
        -webkit-box-orient: vertical;
        -webkit-line-clamp: 2;
        line-clamp: 2;
        font-size: var(--fs-14);
    }

    .lb-score {
        color: var(--c-mute);
        font-size: var(--fs-14);
        white-space: nowrap;
    }

    .lb-score b {
        color: var(--c-chalk);
        font-size: var(--fs-28);
    }

    .lb-date {
        color: var(--c-mute);
        font-size: var(--fs-12);
    }

    .lb-rows {
        display: grid;
        gap: 8px;
        margin: 0;
        padding: 0;
        list-style: none;
    }

    .lb-row {
        display: grid;
        grid-template-columns: 32px minmax(0, 1fr) auto auto;
        align-items: center;
        gap: 10px;
        min-height: 56px;
        padding: 6px 14px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-tile);
        background: var(--c-night-2);
    }

    .lb-row--me {
        border-color: var(--c-you);
        box-shadow: inset 0 0 0 1px var(--c-you);
    }

    .lb-rank {
        color: var(--c-mute);
        font-size: var(--fs-20);
        text-align: center;
    }

    .lb-who {
        display: grid;
    }

    .lb-row .lb-name {
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .lb-row .lb-score b {
        font-size: var(--fs-20);
    }
}
</style>
