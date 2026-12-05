<script setup lang="ts">
import { computed, onMounted, ref, type Component } from 'vue';
import { useRouter } from 'vue-router';
import { api, status } from '../api';
import AssociationsGlyph from '../components/games/associations/Glyph.vue';
import ConnectionsGlyph from '../components/games/connections/Glyph.vue';
import LongestWordGlyph from '../components/games/longest-word/Glyph.vue';
import QuickfireGlyph from '../components/games/quickfire/Glyph.vue';
import StepByStepGlyph from '../components/games/step-by-step/Glyph.vue';
import InstallApp from '../components/InstallApp.vue';
import { useAuth } from '../stores/auth';
import { useConfirm } from '../stores/confirm';
import { GAMES, useGame } from '../stores/game';
import { useVersus } from '../stores/versus';
import type { Game, RoundKey } from '../types';
import BaseButton from '../ui/BaseButton.vue';
import Chip from '../ui/Chip.vue';
import Skeleton from '../ui/Skeleton.vue';

// Home: the way into a match. It reads the match in progress (a 404 is the normal "no game" answer, not an error),
// the last five finished matches, the top three of the leaderboard and the player's stats, and shows them together.
// Single plays (the Games tab) show nowhere here: the values it shows count matches only. A guest gets no Versus card.

interface RecentGame {
    id: number;
    score: number;
    max: number;
    finished_at: string | null;
}

interface TopRow {
    rank: number;
    game_id: number;
    name: string;
    score: number;
    max: number;
    is_me: boolean;
}

interface Stats {
    played: number;
    best: number | null;
    average: number | null;
}

/** Each round's kit colour and glyph (the game's own), in the order the API lists the rounds. */
const KITS: Record<RoundKey, { colour: string; glyph: Component }> = {
    longest_word: { colour: 'var(--kit-longest-word)', glyph: LongestWordGlyph },
    connections: { colour: 'var(--kit-connections)', glyph: ConnectionsGlyph },
    quickfire: { colour: 'var(--kit-quickfire)', glyph: QuickfireGlyph },
    steps: { colour: 'var(--kit-steps)', glyph: StepByStepGlyph },
    associations: { colour: 'var(--kit-associations)', glyph: AssociationsGlyph },
};

const router = useRouter();
const auth = useAuth();
const store = useGame();
const confirm = useConfirm();
const versus = useVersus();

const phase = ref<'loading' | 'ready' | 'error'>('loading');
const game = ref<Game | null>(null);
const recent = ref<RecentGame[]>([]);
const top = ref<TopRow[]>([]);
const stats = ref<Stats | null>(null);
const starting = ref(false);
const startError = ref('');
let loads = 0;

const rounds = computed(() =>
    game.value
        ? (Object.keys(game.value.rounds) as RoundKey[]).map((key) => ({
              key,
              title: GAMES.find((g) => g.key === key)?.title ?? key,
              done: game.value?.rounds[key]?.completed ?? false,
              ...KITS[key],
          }))
        : [],
);
const roundsDone = computed(() => rounds.value.filter((r) => r.done).length);

const dash = (value: number | null): string => (value === null ? '-' : String(value));
const date = (iso: string | null): string => (iso ? new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short' }) : '');

async function load(): Promise<void> {
    const mine = ++loads;
    phase.value = 'loading';
    try {
        const [current, games, board, mineStats] = await Promise.all([
            api
                .get<Game>('/games/current')
                .then((r) => r.data)
                .catch((e: unknown) => {
                    if (status(e) === 404) return null;
                    throw e;
                }),
            api.get<{ data: RecentGame[] }>('/me/games', { params: { page: 1 } }),
            api.get<{ data: TopRow[] }>('/leaderboard'),
            api.get<Stats>('/me/stats'),
        ]);
        if (mine !== loads) return;
        game.value = current;
        // /play opens the game in the store when there is one. With no game in progress, or another game than the one
        // in the store (started in another tab), the store is cleared, so "Kick off" and "Continue match" open the game
        // Home shows (read again at /play), never a finished game left behind. A single play in the store is left
        // alone: /play opens the match scope, which drops it.
        if (store.scope.mode === 'match' && (!current || (store.game && store.game.id !== current.id))) store.clear();
        recent.value = games.data.data.slice(0, 5);
        top.value = board.data.data.slice(0, 3);
        stats.value = mineStats.data;
        phase.value = 'ready';
    } catch {
        if (mine === loads) phase.value = 'error';
    }
}

/** The existing "New game" confirm; then a new game is started and the match opens. */
async function newGame(): Promise<void> {
    if (!(await confirm.ask('Start a new game? Your score will be cleared and new letters drawn.', 'Start over'))) return;
    starting.value = true;
    startError.value = '';
    // Home's New game is always a match, also when the store last showed a single play.
    store.open({ mode: 'match' });
    await store.start();
    starting.value = false;
    if (store.error) startError.value = store.error;
    else await router.push('/play');
}

onMounted(load);
</script>

<template>
    <section class="home">
        <h1 class="sr-only">Home</h1>

        <div v-if="phase === 'loading'" class="home-skel" data-testid="loading" aria-busy="true">
            <Skeleton shape="block" height="236px" />
            <Skeleton shape="block" height="92px" />
            <Skeleton shape="block" height="300px" />
            <Skeleton shape="block" height="200px" />
        </div>

        <div v-else-if="phase === 'error'" class="home-card home-retry">
            <p class="home-retry-title t-display">Something went wrong</p>
            <BaseButton @click="load">Try again</BaseButton>
        </div>

        <template v-else>
            <div class="home-card home-hero floodlit">
                <template v-if="game">
                    <p class="home-kicker">Match in progress</p>
                    <p class="home-score t-number" data-testid="home-score"><span class="home-score-total">{{ game.total }}</span> / {{ game.max }}</p>
                    <p class="home-rounds-done" data-testid="home-rounds-done">{{ roundsDone }} of {{ rounds.length }} rounds</p>
                    <ul class="home-pips">
                        <li v-for="r in rounds" :key="r.key" class="home-pip" :data-done="r.done" :style="{ '--pip': r.colour }">
                            <component :is="r.glyph" :size="22" />
                            <span class="sr-only">{{ r.title }}: {{ r.done ? 'done' : 'not played yet' }}</span>
                        </li>
                    </ul>
                    <div class="home-actions">
                        <RouterLink to="/play" class="home-cta">
                            <span class="home-cta-face">Continue match</span>
                        </RouterLink>
                        <BaseButton variant="secondary" size="lg" :busy="starting" class="home-new" @click="newGame">New game</BaseButton>
                    </div>
                    <p v-if="startError" class="home-error" role="alert">{{ startError }}</p>
                </template>
                <template v-else>
                    <p class="home-kicker">Matchday</p>
                    <p class="home-title t-display">Ready for <span class="home-nowrap">kick-off?</span></p>
                    <p class="home-lead">Five games, one total. Play them in any order.</p>
                    <div class="home-actions">
                        <RouterLink to="/play" class="home-cta">
                            <span class="home-cta-face">Kick off</span>
                        </RouterLink>
                    </div>
                </template>
            </div>

            <RouterLink v-if="auth.user?.guest === false" to="/versus" class="home-card home-versus" data-testid="home-versus">
                <span class="home-versus-text">
                    <span class="home-versus-title t-display">Versus</span>
                    <span class="home-versus-lead">{{
                        versus.duel?.status === 'active' ? 'Battle in progress. Tap to continue.' : 'Challenge a friend to a 1v1 over the five games.'
                    }}</span>
                </span>
                <span class="home-versus-go t-display" aria-hidden="true">VS</span>
            </RouterLink>

            <dl v-if="stats" class="home-card home-stats" data-testid="home-stats">
                <div data-testid="stat-played">
                    <dt>Played</dt>
                    <dd class="t-number">{{ stats.played }}</dd>
                </div>
                <div data-testid="stat-best">
                    <dt>Best</dt>
                    <dd class="t-number">{{ dash(stats.best) }}</dd>
                </div>
                <div data-testid="stat-average">
                    <dt>Average</dt>
                    <dd class="t-number">{{ dash(stats.average) }}</dd>
                </div>
            </dl>

            <section class="home-card home-recent" data-testid="home-recent" aria-labelledby="home-recent-h">
                <div class="home-head">
                    <h2 id="home-recent-h" class="t-display">Last results</h2>
                    <RouterLink v-if="recent.length" to="/history" class="home-more">See all</RouterLink>
                </div>
                <p v-if="!recent.length" class="home-empty">No finished games yet.</p>
                <ol v-else class="home-list">
                    <li v-for="g in recent" :key="g.id" class="home-row" data-testid="recent-result">
                        <span class="home-row-date">{{ date(g.finished_at) }}</span>
                        <span class="home-row-score t-number">{{ g.score }} / {{ g.max }}</span>
                    </li>
                </ol>
            </section>

            <section class="home-card home-top" data-testid="home-top" aria-labelledby="home-top-h">
                <div class="home-head">
                    <h2 id="home-top-h" class="t-display">Top three</h2>
                    <RouterLink v-if="top.length" to="/leaderboard" class="home-more">Full table</RouterLink>
                </div>
                <p v-if="!top.length" class="home-empty">No scores yet.</p>
                <ol v-else class="home-list">
                    <li v-for="row in top" :key="row.game_id" class="home-row" :data-me="row.is_me" data-testid="top-row">
                        <span class="home-rank t-number">{{ row.rank }}</span>
                        <span class="home-name" :title="row.name">{{ row.name }}</span>
                        <Chip v-if="row.is_me" variant="you">You</Chip>
                        <span class="home-row-score t-number">{{ row.score }}</span>
                    </li>
                </ol>
            </section>
        </template>

        <!-- Outside the branches above: an API error does not hide it. -->
        <InstallApp class="home-install" />
    </section>
</template>

<style scoped>
@layer kit {
    .home {
        display: grid;
        grid-template-columns: minmax(0, 1fr);
        gap: 16px;
        width: 100%;
        max-width: 1040px;
        margin: 0 auto;
        text-align: left;
    }

    .home-skel {
        display: grid;
        gap: 16px;
    }

    .home-card {
        padding: 20px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
    }

    /* The hero is lit like the pitch: the floodlight cones and turf stripes of .floodlit, clipped to the card. */
    .home-hero {
        display: grid;
        gap: 10px;
        overflow: hidden;
        padding: 24px 20px;
    }

    .home-kicker {
        margin: 0;
        color: var(--c-mute);
        font: 600 var(--fs-14) / 1.2 var(--font-text);
        letter-spacing: 0.08em;
        text-transform: uppercase;
    }

    .home-title {
        margin: 0;
        font-size: var(--fs-40);
    }

    .home-lead {
        margin: 0;
        color: var(--c-mute);
    }

    .home-score {
        margin: 0;
        color: var(--c-mute);
        font-size: var(--fs-28);
    }

    .home-score-total {
        color: var(--c-you);
        font-size: var(--fs-64);
    }

    .home-rounds-done {
        margin: 0;
        font-weight: 600;
    }

    /* One pip per round in its kit colour: filled with the dark glyph when done, an outline when not. */
    .home-pips {
        display: flex;
        flex-wrap: wrap;
        gap: 10px;
        margin: 4px 0 6px;
        padding: 0;
        list-style: none;
    }

    .home-pip {
        display: grid;
        flex: none;
        place-items: center;
        width: 40px;
        height: 40px;
        border: 2px solid var(--pip);
        border-radius: 50%;
        background: transparent;
        color: var(--pip);
    }

    .home-pip[data-done='true'] {
        background: var(--pip);
        color: var(--c-night);
    }

    .home-actions {
        display: flex;
        flex-wrap: wrap;
        gap: 12px;
        margin-top: 8px;
    }

    .home-actions > * {
        flex: 1 1 140px;
    }

    .home-actions > *,
    .home-nowrap {
        white-space: nowrap;
    }

    .home-actions > .home-cta {
        flex: 2 1 250px;
    }

    /* The main action as a link: the same face on a 4 px lip as the primary BaseButton. */
    .home-cta {
        position: relative;
        display: flex;
        flex-direction: column;
        min-height: 60px;
        padding: 0 0 4px;
        border-radius: var(--r-tile);
        color: var(--c-night);
        font-family: var(--font-display);
        font-size: var(--fs-28);
        font-style: italic;
        font-weight: 800;
        line-height: 1.05;
        letter-spacing: 0.02em;
        text-decoration: none;
        text-transform: uppercase;
        -webkit-tap-highlight-color: transparent;
        touch-action: manipulation;
    }

    .home-cta::before {
        content: '';
        position: absolute;
        right: 0;
        bottom: 0;
        left: 0;
        height: calc(var(--r-tile) + 4px);
        border-radius: 0 0 var(--r-tile) var(--r-tile);
        background: color-mix(in srgb, var(--c-floodlight) 55%, #000);
        transform-origin: 50% 100%;
        transition: transform var(--dur-instant) var(--ease-out);
    }

    .home-cta-face {
        position: relative;
        display: grid;
        flex: 1;
        place-items: center;
        padding: 10px 16px;
        border-radius: var(--r-tile);
        background: var(--c-floodlight);
        text-align: center;
        white-space: nowrap;
        transition: transform var(--dur-instant) var(--ease-out);
    }

    .home-cta:active .home-cta-face {
        transform: translateY(3px);
    }

    .home-cta:active::before {
        transform: scaleY(0.8333);
    }

    .home-error {
        margin: 0;
        color: var(--c-red);
        font-weight: 600;
    }

    .home-versus {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 16px;
        min-height: 72px;
        color: inherit;
        text-decoration: none;
    }

    .home-versus-text {
        display: grid;
        gap: 4px;
        min-width: 0;
    }

    .home-versus-title {
        font-size: var(--fs-28);
    }

    .home-versus-lead {
        color: var(--c-mute);
    }

    .home-versus-go {
        color: var(--c-floodlight);
        font-size: var(--fs-40);
    }

    .home-stats {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 8px;
        margin: 0;
        text-align: center;
    }

    .home-stats dt {
        color: var(--c-mute);
        font: 600 var(--fs-14) / 1.2 var(--font-text);
        letter-spacing: 0.06em;
        text-transform: uppercase;
    }

    .home-stats dd {
        margin: 4px 0 0;
        font-size: var(--fs-40);
    }

    .home-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        margin-bottom: 8px;
    }

    .home-head h2 {
        margin: 0;
        font-size: var(--fs-28);
    }

    .home-more {
        display: inline-flex;
        align-items: center;
        min-height: 48px;
        padding: 0 4px;
        color: var(--c-you);
        font-weight: 600;
        text-decoration: none;
    }

    .home-empty {
        margin: 0;
        color: var(--c-mute);
    }

    .home-list {
        display: grid;
        margin: 0;
        padding: 0;
        list-style: none;
    }

    .home-row {
        display: flex;
        align-items: center;
        gap: 12px;
        min-height: 48px;
        padding: 6px 0;
        border-top: 1px solid var(--c-line);
    }

    .home-row:first-child {
        border-top: 0;
    }

    .home-row[data-me='true'] {
        color: var(--c-you);
    }

    .home-row-date {
        flex: 1;
        color: var(--c-mute);
    }

    .home-row-score {
        margin-left: auto;
        font-size: var(--fs-20);
    }

    .home-rank {
        flex: none;
        width: 1.5em;
        color: var(--c-mute);
        font-size: var(--fs-20);
    }

    .home-name {
        overflow: hidden;
        font-weight: 600;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .home-retry {
        display: grid;
        justify-items: start;
        gap: 16px;
    }

    .home-retry-title {
        margin: 0;
        font-size: var(--fs-28);
    }

    .home-cta:focus-visible {
        outline-offset: 3px;
    }

    @media (min-width: 1024px) {
        .home {
            grid-template-columns: minmax(0, 1.1fr) minmax(0, 1fr);
            grid-template-areas:
                'hero recent'
                'stats top'
                'versus versus';
            align-items: start;
        }

        .home-hero {
            grid-area: hero;
        }

        .home-stats {
            grid-area: stats;
        }

        .home-versus {
            grid-area: versus;
        }

        .home-recent {
            grid-area: recent;
        }

        .home-top {
            grid-area: top;
        }

        .home-skel,
        .home-retry,
        .home-install {
            grid-column: 1 / -1;
        }
    }
}
</style>
