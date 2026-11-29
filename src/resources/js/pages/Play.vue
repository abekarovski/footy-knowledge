<script setup lang="ts">
import { useLocalStorage, useMediaQuery } from '@vueuse/core';
import { computed, defineAsyncComponent, defineComponent, h, nextTick, onBeforeUnmount, ref, watch, type Component, type Ref } from 'vue';
import { useRoute } from 'vue-router';
import { api } from '../api';
import FullTime from '../components/games/full-time/FullTime.vue';
import { nextRound, registry, roundOrder } from '../components/games/registry';
import { withViewTransition } from '../fx/viewTransition';
import RoundIntro from '../kit/RoundIntro.vue';
import type { RailRound } from '../kit/RoundRail.vue';
import MatchShell from '../layouts/MatchShell.vue';
import { useAuth } from '../stores/auth';
import { useConfirm } from '../stores/confirm';
import { useGame, type TabKey } from '../stores/game';
import { on } from '../stores/gameEvents';
import type { GameScope, RoundKey, SingleGameStats } from '../types';
import BaseButton from '../ui/BaseButton.vue';
import type { Tone } from '../ui/ProgressRing.vue';
import Skeleton from '../ui/Skeleton.vue';

// The match page: loads the game, and puts the round the player picked on the stage of the match shell. It shows the
// match on /play and the single play of one game on /games/:key/play (one round and Full Time); vue-router keeps this
// instance when the player goes from one to the other, so the scope is watched, not read once. What this page decides: the loading skeleton and the retry screen, the confirm before Full Time and before a new game, the
// round intro (the first time a round opens in a game), the board's chunk (and the prefetch of the next one) and what
// Full Time needs to know (the previous best, and whether the game finished just now).

const store = useGame();
const auth = useAuth();
const route = useRoute();
const confirm = useConfirm();

const reduced = useMediaQuery('(prefers-reduced-motion: reduce)');
/**
 * The best total before this game (null with no finished game): of the matches (/api/me/stats) or of the single plays
 * of this game (/api/single-games/{key}); 'unknown' until it is read, or when that fails.
 */
const previousBest = ref<number | null | 'unknown'>('unknown');
/** True only when this game finished while this page was open, until Full Time is left: its sequence plays once. */
const animate = ref(false);
const introKey = ref<RoundKey | null>(null);
/** Bumped by "Try again" on a board that failed to load, so the board is asked for again. */
const boardRetry = ref(0);

// What shows while a board's chunk loads (after 150 ms, so a prefetched board never flashes it) and when it fails.
// Inline styles: the async component machinery renders these outside this file's scoped styles.
const BoardLoading = defineComponent({
    name: 'BoardLoading',
    render: () =>
        h('div', { 'data-testid': 'loading', style: 'display:grid;gap:12px;padding:8px 0' }, [
            h(Skeleton, { shape: 'block', height: '72px' }),
            h(Skeleton, { shape: 'block', height: '160px' }),
        ]),
});

const BoardFailed = defineComponent({
    name: 'BoardFailed',
    render: () =>
        h('div', { style: 'display:grid;justify-items:start;gap:12px;padding:16px 0' }, [
            h('p', { class: 't-display', style: 'margin:0;font-size:var(--fs-28)' }, 'Something went wrong'),
            h(BaseButton, { variant: 'secondary', icon: 'RotateCcw', onClick: () => (boardRetry.value += 1) }, () => 'Try again'),
        ]),
});

/** One async component per round: its chunk is its own request, shared with the prefetch. */
const boards = Object.fromEntries(
    (Object.keys(registry) as RoundKey[]).map((key) => [
        key,
        defineAsyncComponent({ loader: registry[key].load, loadingComponent: BoardLoading, errorComponent: BoardFailed, delay: 150 }),
    ]),
) as Record<RoundKey, Component>;

/**
 * The play this page shows: the match on /play, the single play of the route's game on /games/:key/play (an unknown key
 * never gets here). Undefined on any other route, so an instance on its way out never opens or starts a play there.
 */
const routeScope = computed((): GameScope | undefined => {
    if (route.name === 'play') return { mode: 'match' };
    const key = route.params.key;
    if (route.name !== 'game-play' || typeof key !== 'string' || !Object.hasOwn(registry, key)) return undefined;
    return { mode: 'single', key: key as RoundKey };
});

watch(
    () => (routeScope.value?.mode === 'single' ? routeScope.value.key : routeScope.value?.mode),
    () => {
        const next = routeScope.value;
        if (!next) return;
        store.open(next);
        // A single play finished earlier (Full Time, then the player left) is not shown again: its game starts anew.
        // The match keeps its finished game until Home clears it.
        const over = next.mode === 'single' && store.finished;
        if ((!store.game || over) && !store.loading) void store.loadCurrent();
    },
    { immediate: true },
);

/** The side panel's top five: the match leaderboard, or this game's for a single play. */
const leaderboard = computed(() => (store.scope.mode === 'single' ? `/single-games/${store.scope.key}/leaderboard` : '/leaderboard'));

const order = computed(() => roundOrder(store.game));
const unplayed = computed(() => (store.game ? Object.values(store.game.rounds).some((r) => r !== undefined && !r.completed) : false));

const railRounds = computed<RailRound[]>(() => {
    const game = store.game;
    if (!game) return [];
    return order.value.flatMap((key): RailRound[] => {
        if (key === 'end') return [{ key, title: 'Full Time', done: game.status === 'finished', score: game.total, max: game.max }];
        const round = game.rounds[key];
        if (!round) return [];
        const entry = registry[key];
        return [{ key, title: entry.title, kit: entry.kit, glyph: entry.glyph, done: round.completed, score: round.score, max: round.max }];
    });
});

const current = computed(() => (store.tab === 'end' ? null : registry[store.tab]));
/** The selected round of the game; null on Full Time (the store moves a tab the play doesn't have to its round). */
const round = computed(() => (store.tab === 'end' ? null : (store.game?.rounds[store.tab] ?? null)));
const tone = computed<Tone>(() => (current.value ? (current.value.kit.replace('--kit-', '') as Tone) : 'floodlight'));

/** The best total of the player's finished plays of this kind, read when a game opens (before it can finish). Null without one. */
async function loadBest(id: number): Promise<void> {
    previousBest.value = 'unknown';
    const scope = store.scope;
    let best: number | null | 'unknown';
    try {
        best =
            scope.mode === 'single'
                ? (await api.get<SingleGameStats>(`/single-games/${scope.key}`)).data.best
                : ((await api.get<{ best: number | null }>('/me/stats')).data.best ?? null);
    } catch {
        best = 'unknown';
    }
    if (store.game?.id === id) previousBest.value = best;
}

watch(
    () => store.game?.id,
    (id) => {
        animate.value = false;
        if (id !== undefined) void loadBest(id);
    },
    { immediate: true },
);

const offFinished = on('gameFinished', () => (animate.value = true));
onBeforeUnmount(offFinished);

// Leaving Full Time ends its sequence: coming back shows the end state, without the roll-up and the confetti.
watch(
    () => store.tab,
    (tab, old) => {
        if (old === 'end' && tab !== 'end') animate.value = false;
    },
);

// The round intro: the first time a round opens in a game. The rounds shown are remembered per game in
// footy-intro-<game id>. Not under reduced motion, and never on Full Time.
const introStores = new Map<number, Ref<string[]>>();

function shownIntros(gameId: number): Ref<string[]> {
    let shown = introStores.get(gameId);
    if (!shown) {
        shown = useLocalStorage<string[]>(`footy-intro-${gameId}`, []);
        introStores.set(gameId, shown);
    }
    return shown;
}

// The watched value is a string: a new game object with the same tab and id (every move) must not restart the intro.
// The intro is set after the current render, so it never comes in with the shell itself (the shell is on screen first).
watch(
    () => `${store.tab}|${store.game?.id ?? ''}|${reduced.value}`,
    () => {
        introKey.value = null;
        void nextTick(() => {
            const tab = store.tab;
            const id = store.game?.id;
            if (id === undefined || tab === 'end' || reduced.value) return;
            const shown = shownIntros(id);
            if (shown.value.includes(tab)) return;
            shown.value = [...shown.value, tab];
            introKey.value = tab;
        });
    },
    { immediate: true },
);

// The next round's board is fetched while the player is busy with this one.
watch(
    () => `${store.tab}|${store.game?.id ?? ''}`,
    () => {
        if (!store.game) return;
        const next = nextRound(store.game, store.tab);
        if (next === 'end') return;
        const prefetch = (): void => void registry[next].load().catch(() => undefined);
        if (typeof requestIdleCallback === 'function') requestIdleCallback(prefetch, { timeout: 2000 });
        else setTimeout(prefetch, 200);
    },
    { immediate: true, flush: 'post' },
);

/** Full Time finishes the game; with rounds still open the player confirms first. */
async function select(key: string): Promise<void> {
    const to = key as TabKey;
    if (to === 'end' && store.game && !store.finished) {
        if (unplayed.value && !(await confirm.ask('Finish the game now? Anything you haven’t played scores nothing.', 'Finish game'))) {
            return;
        }
        await store.finish();
    }
    await withViewTransition(() => store.go(to));
}

async function startOver(): Promise<void> {
    if (await confirm.ask('Start a new game? Your score will be cleared and new letters drawn.', 'Start over')) {
        await store.start();
    }
}
</script>

<template>
    <div v-if="store.loading && !store.game" class="play-state" data-testid="loading">
        <Skeleton shape="block" height="64px" />
        <Skeleton shape="block" height="48px" />
        <Skeleton shape="block" height="240px" />
    </div>
    <div v-else-if="store.error" class="play-state play-error">
        <p class="play-error-title t-display">Something went wrong</p>
        <p class="play-error-text">{{ store.error }}</p>
        <BaseButton icon="RotateCcw" @click="store.loadCurrent()">Try again</BaseButton>
    </div>
    <MatchShell
        v-else-if="store.game"
        :name="auth.user?.name ?? ''"
        :total="store.game.total"
        :max="store.game.max"
        :rounds="railRounds"
        :current="store.tab"
        :rule="current?.description ?? ''"
        :rule-title="current?.title ?? ''"
        :kit="tone"
        :banner="store.finished && store.tab !== 'end' ? 'This game is finished. Use New game to play again.' : ''"
        :hide-dock="store.tab === 'end'"
        :leaderboard="leaderboard"
        @select="select"
        @new-game="startOver"
    >
        <FullTime v-if="store.tab === 'end'" :key="store.game.id" :game="store.game" :previous-best="previousBest" :animate="animate" />
        <template v-else>
            <RoundIntro
                v-if="introKey && current"
                :key="introKey"
                :title="current.title"
                :rule="current.description"
                :max="store.game.rounds[introKey]?.max ?? 0"
                :kit="current.kit"
                :glyph="current.glyph"
                @done="introKey = null"
            />
            <component
                :is="boards[store.tab]"
                v-if="round"
                :key="`${store.tab}-${store.game.id}-${boardRetry}`"
                :round="round"
                @next="select"
            />
        </template>
    </MatchShell>
</template>

<style scoped>
@layer kit {
    .play-state {
        display: grid;
        align-content: start;
        gap: 12px;
        max-width: 520px;
        min-height: 100dvh;
        margin: 0 auto;
        padding: max(16px, env(safe-area-inset-top)) 16px 16px;
    }

    .play-error {
        justify-items: start;
        align-content: center;
    }

    .play-error-title {
        margin: 0;
        color: var(--c-chalk);
        font-size: var(--fs-28);
    }

    .play-error-text {
        margin: 0;
        color: var(--c-mute);
    }
}
</style>
