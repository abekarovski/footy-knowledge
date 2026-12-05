<script setup lang="ts">
// The HUD parts of kit/ for /dev/kit (e2e/devkit-kit-hud.spec.ts and the visual baselines): ScoreBug, RoundRail in
// both layouts, StatusLine, RoundResult, RoundIntro, PointsFly and the notifications bell with its list, each state in an element with
// data-testid="kit-<part>-<state>". Titles and the rule text come from GAMES, as the match shell's will.
import { computed, ref, useTemplateRef, type Component } from 'vue';
import AssociationsGlyph from '../../components/games/associations/Glyph.vue';
import ConnectionsGlyph from '../../components/games/connections/Glyph.vue';
import LongestWordGlyph from '../../components/games/longest-word/Glyph.vue';
import QuickfireGlyph from '../../components/games/quickfire/Glyph.vue';
import StepByStepGlyph from '../../components/games/step-by-step/Glyph.vue';
import BellButton from '../../kit/BellButton.vue';
import NotificationList from '../../kit/NotificationList.vue';
import PointsFly from '../../kit/PointsFly.vue';
import RoundIntro from '../../kit/RoundIntro.vue';
import RoundRail, { type RailRound } from '../../kit/RoundRail.vue';
import RoundResult from '../../kit/RoundResult.vue';
import ScoreBug from '../../kit/ScoreBug.vue';
import StatusLine from '../../kit/StatusLine.vue';
import { GAMES } from '../../stores/game';
import type { AppNotification } from '../../types';
import BaseButton from '../../ui/BaseButton.vue';

const KIT: Record<string, { kit?: string; glyph?: Component; max: number; score: number | null }> = {
    longest_word: { kit: '--kit-longest-word', glyph: LongestWordGlyph, max: 24, score: 18 },
    connections: { kit: '--kit-connections', glyph: ConnectionsGlyph, max: 16, score: 14 },
    quickfire: { kit: '--kit-quickfire', glyph: QuickfireGlyph, max: 100, score: 35 },
    steps: { kit: '--kit-steps', glyph: StepByStepGlyph, max: 20, score: null },
    associations: { kit: '--kit-associations', glyph: AssociationsGlyph, max: 30, score: null },
    end: { max: 190, score: null },
};

const rounds: RailRound[] = GAMES.map((g) => {
    const k = KIT[g.key];
    return { key: g.key, title: g.title, kit: k.kit, glyph: k.glyph, done: k.score !== null, score: k.score ?? 0, max: k.max };
});

const railCurrent = ref('quickfire');
const listCurrent = ref('quickfire');

// ScoreBug: the done rounds' total; PointsFly lands on its score.
const total = ref(rounds.reduce((sum, r) => sum + (r.done ? r.score : 0), 0));
const bug = useTemplateRef<InstanceType<typeof ScoreBug>>('bug');
const points = useTemplateRef<InstanceType<typeof PointsFly>>('points');

/** As the match does: the score changes at once, the chip flies on top from the tapped element. */
function award(delta: number, event: MouseEvent): void {
    const from = (event.currentTarget as HTMLElement).getBoundingClientRect();
    const to = bug.value?.scoreRect();
    total.value += delta;
    if (to) points.value?.fly({ from, to, delta });
}

// Notifications: fixed times, newest first, the first one unread and the other two read.
function note(id: string, createdAt: string, readAt: string | null): AppNotification {
    return { id, type: 'test', text: 'Test notification: the live connection works.', data: {}, actions: [], link: null, created_at: createdAt, read_at: readAt };
}
const notes: AppNotification[] = [
    note('demo-3', '2026-01-15T19:58:00+00:00', null),
    note('demo-2', '2026-01-15T19:30:00+00:00', '2026-01-15T19:40:00+00:00'),
    note('demo-1', '2026-01-14T08:15:00+00:00', '2026-01-14T09:00:00+00:00'),
];

// Rows with actions and links: an open friend request, an answered one, one the list shows as gone and an invite whose
// Accept is in flight. The labels are the ones the bell passes (notifications/actions.ts, which brings stores along).
function offer(id: string, type: 'friend_request' | 'invite', text: string, open: boolean): AppNotification {
    return {
        id,
        type,
        text,
        data: {},
        actions: open ? ['accept', 'decline'] : [],
        link: type === 'invite' ? '/versus' : '/friends?tab=requests',
        created_at: '2026-01-15T19:45:00+00:00',
        read_at: '2026-01-15T19:50:00+00:00',
    };
}
const offers: AppNotification[] = [
    offer('demo-offer-open', 'friend_request', 'Jo Striker sent you a friend request.', true),
    offer('demo-offer-answered', 'friend_request', 'Pat Sweeper sent you a friend request. Declined.', false),
    offer('demo-offer-gone', 'friend_request', 'Lee Fullback sent you a friend request.', true),
    offer('demo-offer-busy', 'invite', 'Alex Winger challenged you.', true),
];
const offerLabels: Record<string, string> = {
    'friend_request:accept': 'Accept',
    'friend_request:decline': 'Decline',
    'invite:accept': 'Accept',
    'invite:decline': 'Decline',
};
const offerBusy: Record<string, string> = { 'demo-offer-busy': 'accept' };
const offerGone = ['demo-offer-gone'];

// The ringing bell: each "Ring" is a notification arriving live (the badge rises, the icon shakes).
const rings = ref(0);

// RoundIntro: plays over a demo stage with a board button under it.
const quickfire = computed(() => GAMES.find((g) => g.key === 'quickfire')!);
const intro = ref<'idle' | 'playing' | 'done'>('idle');
const introReason = ref('');
const introMs = ref(0);
const boardTaps = ref(0);
let introStart = 0;

function playIntro(): void {
    introStart = performance.now();
    introReason.value = '';
    intro.value = 'playing';
}

function introDone(reason: string): void {
    introMs.value = Math.round(performance.now() - introStart);
    introReason.value = reason;
    intro.value = 'done';
}
</script>

<template>
    <section class="hud-demos" data-testid="devkit-kit-hud">
        <h2 class="hud-demos-title t-display">Kit: HUD</h2>

        <h3 class="hud-demos-sub t-display">ScoreBug</h3>
        <div class="hud-demos-row">
            <ScoreBug
                ref="bug"
                data-testid="kit-scorebug-default"
                name="Floodlight Fan"
                :total="total"
                :max="190"
                label="Quickfire: 35 of 100"
                kit="--kit-quickfire"
            />
            <ScoreBug data-testid="kit-scorebug-plain" name="A very long player name for the plate" :total="0" :max="190" />
        </div>
        <div class="hud-demos-row">
            <BaseButton data-testid="kit-scorebug-add" variant="secondary" size="sm" @click="total += 10">+10</BaseButton>
            <BaseButton data-testid="kit-scorebug-subtract" variant="secondary" size="sm" @click="total -= 5">-5</BaseButton>
            <BaseButton data-testid="kit-points-plus" variant="secondary" size="sm" @click="award(10, $event)">
                Fly +10
            </BaseButton>
            <BaseButton data-testid="kit-points-minus" variant="secondary" size="sm" @click="award(-5, $event)">
                Fly -5
            </BaseButton>
        </div>
        <PointsFly ref="points" />

        <h3 class="hud-demos-sub t-display">RoundRail</h3>
        <div class="hud-demos-rail" data-testid="kit-rail-rail">
            <RoundRail :rounds="rounds" :current="railCurrent" panel-id="kit-rail-rail-panel" @select="railCurrent = $event" />
            <p id="kit-rail-rail-panel" class="hud-demos-text" role="tabpanel">
                Selected: <b data-testid="kit-rail-selected">{{ railCurrent }}</b>
            </p>
        </div>
        <div class="hud-demos-list" data-testid="kit-rail-list">
            <RoundRail
                :rounds="rounds"
                :current="listCurrent"
                layout="list"
                panel-id="kit-rail-list-panel"
                @select="listCurrent = $event"
            />
            <p id="kit-rail-list-panel" class="hud-demos-text" role="tabpanel">
                Selected: <b data-testid="kit-rail-selected">{{ listCurrent }}</b>
            </p>
        </div>

        <h3 class="hud-demos-sub t-display">StatusLine</h3>
        <div class="hud-demos-grid">
            <StatusLine data-testid="kit-status-neutral" head="Question 3 of 10" detail="Pick one of the four answers." />
            <StatusLine data-testid="kit-status-right" state="right" head="Correct, +10" detail="Luka Modrić" />
            <StatusLine data-testid="kit-status-wrong" state="wrong" head="Not that one, −5">
                The answer was <b>Toni Kroos</b>.
            </StatusLine>
        </div>

        <h3 class="hud-demos-sub t-display">RoundResult</h3>
        <RoundResult
            data-testid="kit-result-plate"
            head="Round over"
            detail="You linked 7 of 8."
            :points="14"
            :max="16"
            kit="--kit-connections"
        >
            <template #actions>
                <BaseButton>Next: Quickfire</BaseButton>
            </template>
        </RoundResult>

        <h3 class="hud-demos-sub t-display">Notifications</h3>
        <div class="hud-demos-row">
            <div data-testid="kit-bell-none"><BellButton :unread="0" /></div>
            <div data-testid="kit-bell-3"><BellButton :unread="3" /></div>
            <div data-testid="kit-bell-many"><BellButton :unread="12" /></div>
            <div class="hud-demos-row" data-testid="kit-bell-ring">
                <BellButton :unread="rings" :ring="rings" />
                <BaseButton variant="secondary" size="sm" @click="rings++">Ring</BaseButton>
            </div>
        </div>
        <div class="hud-demos-grid">
            <div class="hud-demos-sheet" data-testid="kit-notifications-empty">
                <NotificationList :items="[]" :highlight="[]" />
            </div>
            <div class="hud-demos-sheet" data-testid="kit-notifications-list">
                <NotificationList :items="notes" :highlight="[]" />
            </div>
            <div class="hud-demos-sheet" data-testid="kit-notifications-actions">
                <NotificationList :items="offers" :highlight="[]" :labels="offerLabels" :busy="offerBusy" :gone="offerGone" />
            </div>
        </div>

        <h3 class="hud-demos-sub t-display">RoundIntro</h3>
        <div class="hud-demos-row">
            <BaseButton data-testid="kit-intro-play" variant="secondary" size="sm" @click="playIntro">Play intro</BaseButton>
            <p class="hud-demos-text">
                State: <b data-testid="kit-intro-state">{{ intro }}</b>, reason:
                <b data-testid="kit-intro-reason">{{ introReason }}</b>, after
                <b data-testid="kit-intro-ms">{{ introMs }}</b> ms, board taps:
                <b data-testid="kit-intro-taps">{{ boardTaps }}</b>
            </p>
        </div>
        <div class="hud-demos-stage" data-testid="kit-intro-stage">
            <BaseButton data-testid="kit-intro-board" variant="secondary" @click="boardTaps++">A board tile</BaseButton>
            <RoundIntro
                v-if="intro === 'playing'"
                :title="quickfire.title"
                :rule="quickfire.description ?? ''"
                :max="100"
                kit="--kit-quickfire"
                :glyph="QuickfireGlyph"
                @done="introDone"
            />
        </div>
    </section>
</template>

<style scoped>
@layer kit {
    .hud-demos {
        display: grid;
        gap: 12px;
        min-width: 0;
    }

    .hud-demos-title {
        margin: 0;
        font-size: var(--fs-28);
    }

    .hud-demos-sub {
        margin: 16px 0 0;
        font-size: var(--fs-20);
        color: var(--c-mute);
    }

    .hud-demos-row {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 12px;
        min-width: 0;
    }

    .hud-demos-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
        gap: 12px;
    }

    .hud-demos-rail {
        display: grid;
        gap: 8px;
        max-width: 480px;
        padding: 8px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-tile);
        background: var(--c-night);
    }

    .hud-demos-list {
        display: grid;
        gap: 8px;
        max-width: 280px;
    }

    .hud-demos-sheet {
        padding: 12px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
    }

    .hud-demos-text {
        margin: 0;
        color: var(--c-mute);
    }

    .hud-demos-text b {
        color: var(--c-chalk);
    }

    .hud-demos-stage {
        position: relative;
        display: grid;
        place-items: center;
        min-height: 320px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night);
        overflow: hidden;
    }
}
</style>
