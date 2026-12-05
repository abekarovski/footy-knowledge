<script setup lang="ts">
import { useEventListener, useMediaQuery } from '@vueuse/core';
import { Flag } from 'lucide-vue-next';
import { computed, onBeforeUnmount, ref, shallowRef, useTemplateRef, watch } from 'vue';
import { api } from '../api';
import NotificationsBell from '../components/NotificationsBell.vue';
import ReportProblem from '../components/ReportProblem.vue';
import { useGameFx } from '../fx/useGameFx';
import ActionDock from '../kit/ActionDock.vue';
import GameStage from '../kit/GameStage.vue';
import OpponentBug from '../kit/OpponentBug.vue';
import PointsFly from '../kit/PointsFly.vue';
import VersusNotice from '../kit/VersusNotice.vue';
import { reportSubject, type ReportSubject } from '../kit/report';
import RoundRail, { type RailRound } from '../kit/RoundRail.vue';
import ScoreBug from '../kit/ScoreBug.vue';
import { GAMES } from '../stores/game';
import { on } from '../stores/gameEvents';
import type { DuelSide, LeaderRow, RoundKey } from '../types';
import type { Tone } from '../ui/ProgressRing.vue';
import Icon from '../ui/Icon.vue';
import Sheet from '../ui/Sheet.vue';

// The match screen: HUD (score bug, round rail, Home, Rules, New game, Notifications), under it the stage (the board, in
// the default slot, and the dock below it, both in GameStage's one scroller) and, from 1024 px, three columns: the round
// list, the stage and a side panel (the rule, the tried guesses and the top five of the leaderboard: the match's, or the
// game's for a single play, `leaderboard`). The rail shows the rounds it is given and Full Time: five for a match, one
// for a single play. It fills the viewport and never scrolls itself: the stage's scroller scrolls when the board and the
// dock are taller than it, and nothing lies over the board. Both rails are in the DOM and CSS shows one: the phone rail
// below 1024 px, the list from 1024 px, so there is always exactly one visible tablist. Full Time puts nothing in the
// dock: `hideDock` hides it there (it stays mounted, so the boards' teleport targets are kept) and the stage takes its
// room.
//
// A battle (/versus/play) adds the opponent's score bug under the player's (`opponent`: the OpponentBug with their
// total and the rounds they finished; the HUD gets the class `is-versus` and its own grid areas), and Forfeit instead
// of New game (`forfeit`; emits `forfeit`). `notice` (with `offset`, the server clock minus the browser clock) takes
// the banner's place for the countdown line of a battle (kit/VersusNotice).
//
// "Report a problem" is a HUD button on every round page (at the end of the rail's row below 1024 px, so the score
// bug keeps its width; beside New game from 1024 px): the board on screen says what a report is about
// (kit/report.ts), the button opens components/ReportProblem in a sheet. When the board has nothing to report
// (Quickfire between its last answer and the result) the button keeps its place, hidden, so nothing moves.
//
// A guest (`guest`) has no "Report a problem" (button and form) and no notifications bell, both account only; the HUD
// gets the class `is-guest`, whose grid areas leave their two tracks out so no empty gap stays.
//
// It also owns what is true for the whole match: sound and haptics on game events (useGameFx), and the points flying
// from the last tap in the stage or the dock to the score bug.

const props = withDefaults(
    defineProps<{
        name: string;
        total: number;
        max: number;
        rounds: RailRound[];
        /** The selected round's key. */
        current: string;
        /** The selected round's rule (GAMES in stores/game.ts); empty on Full Time. */
        rule: string;
        ruleTitle: string;
        /** The stage's colour: the round's tone, floodlight on Full Time. */
        kit: Tone;
        /** The finished-game notice, under the HUD (in its row from 1024 px); empty for none. */
        banner?: string;
        /** Hide the dock (Full Time, which has nothing in it). */
        hideDock?: boolean;
        /** The API path of the side panel's leaderboard (`{ data: LeaderRow[] }`); null for none (a battle). */
        leaderboard?: string | null;
        /** A battle: the opponent's side, shown in a score bug beside the player's. Null for a match or a single play. */
        opponent?: DuelSide | null;
        /** A battle in progress: Forfeit takes New game's place. */
        forfeit?: boolean;
        /** A battle's countdown line (the opponent is disconnected, or the finish deadline runs), in the banner's place. */
        notice?: { kind: 'away' | 'deadline'; role: 'waiting' | 'playing'; name: string; untilMs: number } | null;
        /** Server clock minus browser clock in ms, for the notice. */
        offset?: number;
        /** A guest's match: no "Report a problem" and no notifications bell. */
        guest?: boolean;
    }>(),
    { leaderboard: '/leaderboard', opponent: null, forfeit: false, notice: null, offset: 0, guest: false },
);

const emit = defineEmits<{ select: [key: string]; newGame: []; forfeit: [] }>();

const STAGE_ID = 'match-stage';
/** A tap older than this does not start a points flight (a timer scored, not the tap). */
const TAP_MAX_AGE_MS = 4000;

const root = useTemplateRef<HTMLElement>('root');
const bug = useTemplateRef<InstanceType<typeof ScoreBug>>('bug');
const points = useTemplateRef<InstanceType<typeof PointsFly>>('points');
const rulesOpen = ref(false);
/** The dock's height as ActionDock measures it: the room GameStage keeps free for it under the board. */
const reserve = ref<number | null>(null);
const report = reportSubject();
const reportOpen = ref(false);
// The form stays mounted from the first board on, with the last subject: unmounting it while its sheet still fades
// out (a tab tapped right after a send) would leave the closing sheet behind.
const reportForm = shallowRef<ReportSubject | null>(null);
watch(
    report,
    (subject) => {
        if (subject) reportForm.value = subject;
        else reportOpen.value = false;
    },
    { immediate: true },
);
const wide = useMediaQuery('(min-width: 1024px)');
// The same breakpoints as the compact score bug below (CSS), for the opponent's bug.
const compact = useMediaQuery('(max-width: 479.98px), (max-height: 639.98px) and (max-width: 639.98px)');
const top = ref<LeaderRow[]>([]);

const opponentRounds = computed(() =>
    props.opponent
        ? (Object.keys(props.opponent.rounds) as RoundKey[]).map((key) => ({
              key,
              label: GAMES.find((g) => g.key === key)?.title ?? key,
              done: props.opponent?.rounds[key]?.completed === true,
          }))
        : [],
);

useGameFx();

// Points flights: from the box of the last thing tapped in the stage or the dock, else from the middle of the stage
// as far as its scroller shows it.
let lastTap: { rect: DOMRect; at: number } | null = null;

function noteTap(event: PointerEvent): void {
    const target = event.target instanceof Element ? event.target : null;
    if (!target || !target.closest('[data-testid="stage"], [data-testid="dock"]')) return;
    const control = target.closest('button, [role="button"], a, input, [role="option"]') ?? target;
    lastTap = { rect: control.getBoundingClientRect(), at: performance.now() };
}

useEventListener(root, 'pointerdown', noteTap, { capture: true, passive: true });

function flightStart(): DOMRect | null {
    if (lastTap && performance.now() - lastTap.at < TAP_MAX_AGE_MS) return lastTap.rect;
    const stage = root.value?.querySelector('[data-testid="stage"]')?.getBoundingClientRect();
    const view = root.value?.querySelector('[data-testid="stage-scroll"]')?.getBoundingClientRect();
    if (!stage || !view) return null;
    const top = Math.max(stage.top, view.top);
    const bottom = Math.min(stage.bottom, view.bottom);
    // The stage scrolled out of view altogether (a long dock on a very short screen): the scroller's middle.
    const y = bottom > top ? (top + bottom) / 2 : view.top + view.height / 2;
    return new DOMRect(stage.left + stage.width / 2, y, 0, 0);
}

const offs = [
    on('points', ({ delta }) => {
        const from = flightStart();
        const to = bug.value?.scoreRect();
        if (from && to) points.value?.fly({ from, to, delta });
    }),
];
onBeforeUnmount(() => offs.forEach((off) => off()));

// The top five of the leaderboard, for the side panel: fetched once the panel is on screen (again for another
// leaderboard) and after a game finishes. A failure leaves the list empty; the panel is not worth an error screen.
async function loadTop(): Promise<void> {
    const path = props.leaderboard;
    if (!path) return;
    try {
        const rows = (await api.get<{ data: LeaderRow[] }>(path)).data.data.slice(0, 5);
        if (path === props.leaderboard) top.value = rows;
    } catch {
        // the panel just stays without it
    }
}

let loadedTop: string | null = null;
watch(
    [wide, () => props.leaderboard],
    ([isWide, path]) => {
        if (isWide && path && loadedTop !== path) {
            if (loadedTop !== null) top.value = [];
            loadedTop = path;
            void loadTop();
        }
        if (!path) {
            loadedTop = null;
            top.value = [];
        }
    },
    { immediate: true },
);
offs.push(
    on('gameFinished', () => {
        if (wide.value) void loadTop();
    }),
);

</script>

<template>
    <div ref="root" class="match" data-testid="match">
        <header class="hud" :class="{ 'is-versus': opponent, 'is-guest': guest }">
            <div class="hud-actions">
                <RouterLink to="/" class="hud-btn hud-home" aria-label="Home">
                    <Icon name="Home" :size="24" />
                    <span class="hud-text" aria-hidden="true">Home</span>
                </RouterLink>
                <button v-if="rule" type="button" class="hud-btn hud-rules" aria-label="Rules" @click="rulesOpen = true">
                    <Icon name="Info" :size="24" />
                    <span class="hud-text" aria-hidden="true">Rules</span>
                </button>
                <button
                    v-if="rule && !guest"
                    type="button"
                    class="hud-btn hud-report"
                    aria-label="Report a problem"
                    :style="report && report.available !== false ? undefined : { visibility: 'hidden' }"
                    @click="reportOpen = true"
                >
                    <Flag :size="24" :stroke-width="2.25" aria-hidden="true" focusable="false" />
                    <span class="hud-text" aria-hidden="true">Report</span>
                </button>
                <button v-if="forfeit" type="button" class="hud-btn hud-forfeit" aria-label="Forfeit" data-testid="hud-forfeit" @click="emit('forfeit')">
                    <Icon name="LogOut" :size="24" />
                    <span class="hud-text" aria-hidden="true">Forfeit</span>
                </button>
                <button v-else-if="!opponent" type="button" class="hud-btn hud-new" aria-label="New game" @click="emit('newGame')">
                    <Icon name="RotateCcw" :size="24" />
                    <span class="hud-text" aria-hidden="true">New game</span>
                </button>
                <NotificationsBell v-if="!guest" class="hud-bell" />
            </div>
            <ScoreBug ref="bug" class="hud-bug" :name="name" :total="total" :max="max" />
            <OpponentBug
                v-if="opponent"
                class="hud-opp"
                :name="opponent.name"
                :total="opponent.total"
                :rounds="opponentRounds"
                :compact="compact"
                :away="opponent.away_until_ms !== null"
            />
            <RoundRail class="hud-rail" layout="rail" :rounds="rounds" :current="current" :panel-id="STAGE_ID" @select="emit('select', $event)" />
            <p v-if="banner" class="hud-banner" data-testid="finished-banner">{{ banner }}</p>
            <VersusNotice
                v-else-if="notice"
                class="hud-banner"
                :kind="notice.kind"
                :role="notice.role"
                :name="notice.name"
                :until-ms="notice.untilMs"
                :offset="offset"
            />
        </header>

        <div class="list" data-testid="round-list">
            <RoundRail layout="list" :rounds="rounds" :current="current" :panel-id="STAGE_ID" @select="emit('select', $event)" />
        </div>

        <GameStage :id="STAGE_ID" class="stage" :kit="kit" :dock="!hideDock" :reserve="reserve">
            <slot />
            <template #dock>
                <ActionDock class="dock" @reserve="reserve = $event" />
            </template>
        </GameStage>

        <aside class="side" data-testid="side-panel" aria-label="About this round">
            <template v-if="rule">
                <h2 class="side-title t-display">{{ ruleTitle }}</h2>
                <p class="side-rule">{{ rule }}</p>
            </template>
            <div id="side-tried" class="side-tried"></div>
            <section v-if="top.length" class="side-top" aria-labelledby="side-top-title">
                <h2 id="side-top-title" class="side-title t-display">Top five</h2>
                <ol class="side-rows">
                    <li v-for="row in top" :key="row.game_id" class="side-row" :data-me="row.is_me ? 'true' : 'false'" data-testid="side-leaderboard-row">
                        <span class="side-rank t-number">{{ row.rank }}</span>
                        <span class="side-name" :title="row.name">{{ row.name }}</span>
                        <span class="side-score t-number">{{ row.score }}</span>
                    </li>
                </ol>
            </section>
        </aside>

        <PointsFly ref="points" />

        <Sheet :open="rulesOpen" :title="ruleTitle" @close="rulesOpen = false">
            <p class="rules-text">{{ rule }}</p>
        </Sheet>
        <ReportProblem v-if="reportForm && !guest" :open="reportOpen" :subject="reportForm" @close="reportOpen = false" />
    </div>
</template>

<style scoped>
@layer kit {
    /* The match fills the viewport and does not scroll; the stage, with the dock in it, scrolls inside itself. */
    .match {
        position: relative;
        display: grid;
        grid-template-columns: minmax(0, 1fr);
        grid-template-rows: auto minmax(0, 1fr);
        grid-template-areas:
            'hud'
            'stage';
        height: 100dvh;
        overflow: hidden;
    }

    .hud {
        position: relative;
        grid-area: hud;
        display: grid;
        grid-template-columns: auto minmax(0, 1fr) auto auto auto;
        grid-template-areas:
            'home bug rules new bell'
            'rail rail rail rail report';
        align-items: center;
        gap: 6px 8px;
        padding: max(8px, env(safe-area-inset-top)) max(12px, env(safe-area-inset-right)) 4px max(12px, env(safe-area-inset-left));
    }

    .hud-actions {
        display: contents;
    }

    .hud-home {
        grid-area: home;
    }

    .hud-rules {
        grid-area: rules;
    }

    .hud-new {
        grid-area: new;
    }

    .hud-report {
        grid-area: report;
    }

    .hud-forfeit {
        grid-area: forfeit;
    }

    .hud-bell {
        grid-area: bell;
    }

    .hud-bug {
        grid-area: bug;
        justify-self: start;
    }

    .hud-opp {
        grid-area: opp;
        justify-self: start;
    }

    /* A battle: the opponent's bug under the player's, the buttons span both rows. Forfeit sits beside the bell. */
    .hud.is-versus {
        grid-template-columns: auto minmax(0, 1fr) auto auto auto;
        grid-template-areas:
            'home bug rules forfeit bell'
            'home opp rules forfeit bell'
            'rail rail rail rail report';
    }

    /* A guest: no Report and no bell. A guest plays no battle, so never with is-versus. */
    .hud.is-guest {
        grid-template-columns: auto minmax(0, 1fr) auto auto;
        grid-template-areas:
            'home bug rules new'
            'rail rail rail rail';
    }

    /* 2 px gaps: from 360 px wide six 44 px tabs fit beside the report button. */
    .hud > .hud-rail {
        grid-area: rail;
        gap: 2px;
    }

    /* The notice (the finished banner or a battle's countdown) lies over nothing: below 1024 px a 14 px line in a HUD row
       of its own while it shows, pulled into the row gap above and the HUD's bottom padding so it costs the board 14 px
       and no more (a finished Associations round still fits a 390x844 phone); from 1024 px a pill in the HUD row. */
    .hud-banner {
        grid-column: 1 / -1;
        justify-self: center;
        width: fit-content;
        margin: -4px 0 -2px;
        padding: 0 8px;
        border-radius: var(--r-chip);
        background: var(--c-night-2);
        font: 600 var(--fs-12) / 14px var(--font-text);
    }

    .hud-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        min-width: 48px;
        min-height: 48px;
        padding: 0 12px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-tile);
        background: var(--c-night-2);
        color: var(--c-chalk);
        font: 800 italic var(--fs-16) / 1 var(--font-display);
        letter-spacing: 0.04em;
        text-decoration: none;
        text-transform: uppercase;
        cursor: pointer;
        -webkit-tap-highlight-color: transparent;
    }

    /* Pressed: down 2 px, unless motion is reduced. */
    @media (prefers-reduced-motion: no-preference) {
        .hud-btn:active {
            transform: translateY(2px);
        }
    }

    /* Icon only below 640 px: with the bell there are five 48 px buttons beside the score bug. The buttons keep their
       names for assistive tech. */
    @media (max-width: 639.98px) {
        .hud-text {
            display: none;
        }
    }

    /* The score bug takes compact sizes below 480 px wide (at 360 px its column is 112 px beside four 48 px buttons)
       and in the narrow and short layout, where it shares its row with the rail. */
    @media (max-width: 479.98px), (max-height: 639.98px) and (max-width: 639.98px) {
        .hud-bug :deep(.kit-bug-name) {
            padding: 4px 6px;
            font-size: var(--fs-14);
        }

        .hud-bug :deep(.kit-bug-score) {
            padding: 4px 8px;
            font-size: var(--fs-20);
        }

        .hud-bug :deep(.kit-bug-max) {
            font-size: var(--fs-12);
        }
    }

    .list,
    .side {
        display: none;
    }

    .match > .stage {
        grid-area: stage;
        min-height: 0;
    }

    .rules-text {
        margin: 0;
        font: 400 var(--fs-16) / 1.5 var(--font-text);
    }

    /* Short screens below 1024 px (a landscape phone, or a phone with the keyboard open): the HUD folds to one row. */
    @media (max-height: 639.98px) and (max-width: 1023.98px) {
        .hud {
            padding-top: max(4px, env(safe-area-inset-top));
        }
    }

    @media (max-height: 639.98px) and (min-width: 640px) and (max-width: 1023.98px) {
        .hud {
            grid-template-columns: auto auto minmax(0, 1fr) auto auto auto auto;
            grid-template-areas: 'home bug rail rules report new bell';
        }

        .hud.is-guest {
            grid-template-columns: auto auto minmax(0, 1fr) auto auto;
            grid-template-areas: 'home bug rail rules new';
        }

        /* One more 48 px button on the row: icons only. */
        .hud-text {
            display: none;
        }

        /* A battle: the two bugs stack beside the rail, Forfeit and the bell close the row. */
        .hud.is-versus {
            grid-template-columns: auto auto minmax(0, 1fr) auto auto auto auto;
            grid-template-areas:
                'home bug rail rules report forfeit bell'
                'home opp rail rules report forfeit bell';
        }
    }

    /* Narrow and short: the score bug and the rail share the row, the buttons take a row of their own. The row stays
       while an input has the focus: the dock follows the board under the HUD, so a HUD that changed its height on focus
       and blur would move Lock in or Guess away under the tap, which blurs the input first. */
    @media (max-height: 639.98px) and (max-width: 639.98px) {
        .hud,
        .hud.is-guest {
            grid-template-columns: minmax(0, 1fr) auto;
            grid-template-areas:
                'bug rail'
                'actions actions';
        }

        .hud.is-versus {
            grid-template-columns: minmax(0, 1fr) auto;
            grid-template-areas:
                'bug rail'
                'opp rail'
                'actions actions';
        }

        .hud-actions {
            grid-area: actions;
            display: flex;
            justify-content: space-between;
            gap: 8px;
        }

        .hud-btn {
            min-height: 44px;
        }

        .hud-bell :deep(.kit-bell) {
            width: 44px;
            height: 44px;
        }
    }

    /* Narrow and short, and below 360 px wide (the rail beside the report button): 40 px tabs with no gaps. */
    @media (max-height: 639.98px) and (max-width: 639.98px), (max-width: 359.98px) {
        .hud > .hud-rail {
            gap: 0;
        }

        .hud-rail :deep(.kit-rail-tab) {
            min-width: 40px;
        }
    }

    /* On a short screen the dock gives the board the room: tighter padding and gaps. The keyboard's room (--dock-lift,
       ActionDock) stays under it. */
    @media (max-height: 700px) and (max-width: 1023.98px) {
        .match .dock {
            --dock-gap: 6px;

            padding-top: 8px;
            padding-bottom: calc(max(8px, env(safe-area-inset-bottom)) + var(--dock-lift, 0px));
        }
    }

    /* From 1024 px: the round list, the board and the side panel in three columns, the left nav rail beside them. */
    @media (min-width: 1024px) {
        .match {
            grid-template-columns: 264px minmax(0, 1fr) 320px;
            grid-template-areas:
                'hud hud hud'
                'list stage side';
        }

        .hud {
            grid-template-columns: auto minmax(0, 1fr) auto auto auto;
            grid-template-areas: 'bug banner report new bell';
            padding: 16px 24px 8px;
        }

        .hud.is-guest {
            grid-template-columns: auto minmax(0, 1fr) auto;
            grid-template-areas: 'bug banner new';
        }

        /* The banner column keeps the width of a notice without its name (VersusNotice); long names in the bugs give
           way to it (min-width: 0, and the bugs are no wider than their columns). */
        .hud.is-versus {
            grid-template-columns: auto auto minmax(auto, 1fr) auto auto auto;
            grid-template-areas: 'bug opp banner report forfeit bell';
        }

        .hud > .hud-bug,
        .hud > .hud-opp {
            min-width: 0;
        }

        .hud-banner {
            grid-area: banner;
            margin: 0;
            padding: 6px 10px;
            border: 1px solid var(--c-line);
            font-size: var(--fs-14);
            line-height: 1.25;
        }

        .hud > .hud-rail,
        .hud-actions > .hud-home,
        .hud-actions > .hud-rules {
            display: none;
        }

        .list {
            grid-area: list;
            display: block;
            min-height: 0;
            padding: 8px 8px 16px 24px;
            overflow-y: auto;
        }

        .side {
            grid-area: side;
            display: block;
            min-height: 0;
            padding: 8px 24px 16px 8px;
            overflow-y: auto;
        }

        .match .dock {
            border-radius: var(--r-card);
            margin-bottom: 16px;
        }
    }

    .side-title {
        margin: 0 0 6px;
        color: var(--c-mute);
        font-size: var(--fs-16);
    }

    .side-rule {
        margin: 0 0 16px;
        font: 400 var(--fs-16) / 1.5 var(--font-text);
    }

    .side-tried {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
        margin-bottom: 16px;
    }

    .side-tried:empty {
        display: none;
    }

    .side-rows {
        display: grid;
        gap: 4px;
        margin: 0;
        padding: 0;
        list-style: none;
    }

    .side-row {
        display: grid;
        grid-template-columns: 28px minmax(0, 1fr) auto;
        align-items: center;
        gap: 8px;
        min-height: 40px;
        padding: 4px 10px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-chip);
        background: var(--c-night-2);
    }

    .side-row[data-me='true'] {
        border-color: var(--c-you);
    }

    .side-rank {
        color: var(--c-mute);
        font-size: var(--fs-16);
    }

    .side-name {
        overflow: hidden;
        font: 600 var(--fs-14) / 1.2 var(--font-text);
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .side-score {
        color: var(--c-you);
        font-size: var(--fs-20);
    }
}
</style>
