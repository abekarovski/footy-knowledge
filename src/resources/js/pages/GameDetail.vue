<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { api } from '../api';
import { registry } from '../components/games/registry';
import type { RoundKey, SingleGameStats } from '../types';
import BaseButton from '../ui/BaseButton.vue';
import Icon from '../ui/Icon.vue';
import Skeleton from '../ui/Skeleton.vue';

// One game's page (/games/:key): the player's best, played and average over their finished single plays of it, the
// way to play it ("Continue" while a play is in progress), its leaderboard and the newest finished plays.

const props = defineProps<{ game: RoundKey }>();

const stats = ref<SingleGameStats | null>(null);
const failed = ref(false);
const entry = computed(() => registry[props.game]);
const dash = (value: number | null): string => (value === null ? '-' : String(value));
const date = (iso: string): string =>
    new Date(iso).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });

// Only the newest request writes: vue-router keeps this page's instance between two games.
let loads = 0;

async function load(): Promise<void> {
    const mine = ++loads;
    failed.value = false;
    stats.value = null;
    try {
        const data = (await api.get<SingleGameStats>(`/single-games/${props.game}`)).data;
        if (mine === loads) stats.value = data;
    } catch {
        if (mine === loads) failed.value = true;
    }
}

watch(() => props.game, load, { immediate: true });
</script>

<template>
    <section class="gd" :style="{ '--kit': `var(${entry.kit})` }" :aria-busy="stats === null && !failed ? 'true' : undefined">
        <RouterLink to="/games" class="gd-back">
            <Icon name="ChevronLeft" :size="20" />
            <span>All games</span>
        </RouterLink>

        <div class="gd-head">
            <span class="gd-glyph"><component :is="entry.glyph" :size="32" /></span>
            <h1 class="gd-title t-display">{{ entry.title }}</h1>
        </div>
        <p class="gd-desc">{{ entry.description }}</p>

        <div v-if="failed" class="gd-card gd-retry">
            <p class="gd-retry-text">Something went wrong</p>
            <BaseButton variant="secondary" icon="RotateCcw" @click="load">Try again</BaseButton>
        </div>

        <div v-else-if="stats === null" class="gd-loading" data-testid="loading">
            <Skeleton shape="block" height="96px" />
            <Skeleton shape="block" height="60px" />
            <Skeleton v-for="i in 3" :key="i" shape="block" height="48px" />
        </div>

        <template v-else>
            <dl class="gd-card gd-stats" data-testid="single-stats">
                <div>
                    <dt>Played</dt>
                    <dd class="t-number" data-testid="single-played">{{ stats.played }}</dd>
                </div>
                <div>
                    <dt>Best</dt>
                    <dd class="t-number" data-testid="single-best">{{ dash(stats.best) }}</dd>
                </div>
                <div>
                    <dt>Average</dt>
                    <dd class="t-number" data-testid="single-average">{{ dash(stats.average) }}</dd>
                </div>
            </dl>

            <div class="gd-actions">
                <RouterLink :to="`/games/${game}/play`" class="gd-play">
                    <span class="gd-play-face">{{ stats.in_progress ? 'Continue' : 'Play' }}</span>
                </RouterLink>
                <RouterLink :to="`/games/${game}/leaderboard`" class="gd-more">
                    <Icon name="Trophy" :size="20" />
                    <span>{{ entry.title }} leaderboard</span>
                </RouterLink>
            </div>

            <section class="gd-card" aria-labelledby="gd-history-h">
                <h2 id="gd-history-h" class="gd-h2 t-display">Your games</h2>
                <p v-if="!stats.history.length" class="gd-empty">No finished games yet.</p>
                <ol v-else class="gd-list">
                    <li v-for="h in stats.history" :key="h.id" class="gd-row" data-testid="single-history-row">
                        <span class="gd-row-date">{{ date(h.finished_at) }}</span>
                        <span class="gd-row-score" data-testid="single-history-score"><b class="t-number">{{ h.score }}</b> / {{ h.max }}</span>
                    </li>
                </ol>
            </section>
        </template>
    </section>
</template>

<style scoped>
@layer kit {
    .gd {
        display: grid;
        align-content: start;
        gap: 20px;
        width: 100%;
        max-width: 640px;
        margin: 0 auto;
        padding: 20px 16px;
    }

    .gd-back {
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

    .gd-head {
        display: flex;
        align-items: center;
        gap: 12px;
    }

    .gd-glyph {
        display: grid;
        flex: none;
        place-items: center;
        width: 52px;
        height: 52px;
        border-radius: var(--r-tile);
        background: color-mix(in srgb, var(--kit) 18%, var(--c-night));
        color: var(--kit);
    }

    .gd-title {
        margin: 0;
        font-size: var(--fs-40);
        font-weight: 900;
        overflow-wrap: anywhere;
    }

    .gd-desc {
        margin: -8px 0 0;
        color: var(--c-mute);
        line-height: 1.4;
    }

    .gd-card {
        padding: 16px 20px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
    }

    .gd-retry {
        display: grid;
        justify-items: center;
        gap: 16px;
        padding: 32px 16px;
    }

    .gd-retry-text {
        margin: 0;
        font: 800 italic var(--fs-28) / 1.1 var(--font-display);
        text-transform: uppercase;
    }

    .gd-loading {
        display: grid;
        gap: 12px;
    }

    .gd-stats {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 8px;
        margin: 0;
        text-align: center;
    }

    .gd-stats dt {
        color: var(--c-mute);
        font: 600 var(--fs-14) / 1.2 var(--font-text);
        letter-spacing: 0.06em;
        text-transform: uppercase;
    }

    .gd-stats dd {
        margin: 4px 0 0;
        font-size: var(--fs-40);
    }

    .gd-actions {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 12px 20px;
    }

    /* Play as a link: the same face on a 4 px lip as the primary BaseButton, in the game's kit colour. */
    .gd-play {
        position: relative;
        display: flex;
        flex: 1 1 220px;
        flex-direction: column;
        min-height: 60px;
        padding: 0 0 4px;
        border-radius: var(--r-tile);
        color: var(--c-night);
        font: italic 800 var(--fs-28) / 1.05 var(--font-display);
        letter-spacing: 0.02em;
        text-decoration: none;
        text-transform: uppercase;
        -webkit-tap-highlight-color: transparent;
        touch-action: manipulation;
    }

    .gd-play::before {
        content: '';
        position: absolute;
        right: 0;
        bottom: 0;
        left: 0;
        height: calc(var(--r-tile) + 4px);
        border-radius: 0 0 var(--r-tile) var(--r-tile);
        background: color-mix(in srgb, var(--kit) 55%, #000);
        transform-origin: 50% 100%;
        transition: transform var(--dur-instant) var(--ease-out);
    }

    .gd-play-face {
        position: relative;
        display: grid;
        flex: 1;
        place-items: center;
        padding: 10px 16px;
        border-radius: var(--r-tile);
        background: var(--kit);
        white-space: nowrap;
        transition: transform var(--dur-instant) var(--ease-out);
    }

    .gd-play:active .gd-play-face {
        transform: translateY(3px);
    }

    .gd-play:active::before {
        transform: scaleY(0.8333);
    }

    .gd-more {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        min-height: 48px;
        padding: 0 4px;
        color: var(--c-you);
        font-weight: 600;
        text-decoration: none;
    }

    .gd-h2 {
        margin: 0 0 8px;
        font-size: var(--fs-28);
    }

    .gd-empty {
        margin: 0;
        color: var(--c-mute);
    }

    .gd-list {
        display: grid;
        margin: 0;
        padding: 0;
        list-style: none;
    }

    .gd-row {
        display: flex;
        align-items: center;
        gap: 12px;
        min-height: 48px;
        padding: 6px 0;
        border-top: 1px solid var(--c-line);
    }

    .gd-row:first-child {
        border-top: 0;
    }

    .gd-row-date {
        flex: 1;
        color: var(--c-mute);
    }

    .gd-row-score {
        color: var(--c-mute);
        font-size: var(--fs-14);
        white-space: nowrap;
    }

    .gd-row-score b {
        color: var(--c-you);
        font-size: var(--fs-20);
    }
}
</style>
