<script setup lang="ts">
// The versus parts of kit/ for /dev/kit (e2e/devkit-kit-versus.spec.ts and the visual baselines): OpponentBug,
// InviteBanner, VersusIntro and VersusNotice, each state in an element with data-testid="kit-<part>-<state>". The
// stable states run on a frozen clock (`frozen-at`), so a screenshot never shows a moving number; the "expiring"
// banner and the "ticking" notice run on the real clock to show the countdown.
import { ref } from 'vue';
import InviteBanner from '../../kit/InviteBanner.vue';
import OpponentBug, { type OpponentRound } from '../../kit/OpponentBug.vue';
import VersusIntro from '../../kit/VersusIntro.vue';
import VersusNotice from '../../kit/VersusNotice.vue';
import { GAMES } from '../../stores/game';
import BaseButton from '../../ui/BaseButton.vue';

/** The frozen browser clock of the stable states, ms. */
const FROZEN = 1_800_000_000_000;

function rounds(done: number): OpponentRound[] {
    return GAMES.filter((g) => g.key !== 'end').map((g, i) => ({ key: g.key, label: g.title, done: i < done }));
}

// InviteBanner: the last event any banner emitted, and the expiring one on the real clock with a server offset of
// 5 s (a countdown that ignored the offset would start at 8).
const SERVER_OFFSET = 5_000;
const lastEvent = ref('none');
const expiresAt = ref(Date.now() + SERVER_OFFSET + 3_000);
const showFixed = ref(false);

function restart(): void {
    expiresAt.value = Date.now() + SERVER_OFFSET + 3_000;
}

// VersusIntro: plays over the page; counts its done events.
const intro = ref<'idle' | 'playing' | 'done'>('idle');
const introMs = ref(0);
const introDone = ref(0);
let introStart = 0;

function playIntro(): void {
    introStart = performance.now();
    intro.value = 'playing';
}

function onIntroDone(): void {
    introMs.value = Math.round(performance.now() - introStart);
    introDone.value++;
    intro.value = 'done';
}

// VersusNotice on the real clock: 2:05 left with the same server offset, and one already past (0:00).
const tickingUntil = Date.now() + SERVER_OFFSET + 125_000;
const expiredUntil = Date.now() - 5_000;
</script>

<template>
    <section class="vs-demos" data-testid="devkit-kit-versus">
        <h2 class="vs-demos-title t-display">Kit: Versus</h2>

        <h3 class="vs-demos-sub t-display">OpponentBug</h3>
        <div class="vs-demos-grid">
            <div data-testid="kit-opponent-bug-none"><OpponentBug name="Rival Rob" :total="0" :rounds="rounds(0)" /></div>
            <div data-testid="kit-opponent-bug-three"><OpponentBug name="Rival Rob" :total="67" :rounds="rounds(3)" /></div>
            <div data-testid="kit-opponent-bug-finished"><OpponentBug name="Rival Rob" :total="131" :rounds="rounds(5)" /></div>
            <div data-testid="kit-opponent-bug-compact"><OpponentBug name="Rival Rob" :total="67" :rounds="rounds(3)" compact /></div>
            <div data-testid="kit-opponent-bug-away"><OpponentBug name="Rival Rob" :total="67" :rounds="rounds(3)" away /></div>
            <div class="vs-demos-narrow" data-testid="kit-opponent-bug-long">
                <OpponentBug name="A very long player name for the plate" :total="67" :rounds="rounds(3)" />
            </div>
        </div>

        <h3 class="vs-demos-sub t-display">InviteBanner</h3>
        <div class="vs-demos-stack">
            <div data-testid="kit-invite-banner-incoming">
                <InviteBanner
                    static
                    variant="incoming"
                    name="Floodlight Fan"
                    :expires-at-ms="FROZEN + 15_000"
                    :offset="0"
                    :frozen-at="FROZEN"
                    @accept="lastEvent = 'accept'"
                    @decline="lastEvent = 'decline'"
                    @cancel="lastEvent = 'cancel'"
                />
            </div>
            <div data-testid="kit-invite-banner-outgoing">
                <InviteBanner
                    static
                    variant="outgoing"
                    name="Rival Rob"
                    :expires-at-ms="FROZEN + 15_000"
                    :offset="0"
                    :frozen-at="FROZEN"
                    @accept="lastEvent = 'accept'"
                    @decline="lastEvent = 'decline'"
                    @cancel="lastEvent = 'cancel'"
                />
            </div>
            <div data-testid="kit-invite-banner-busy">
                <InviteBanner
                    static
                    busy
                    variant="incoming"
                    name="Floodlight Fan"
                    :expires-at-ms="FROZEN + 15_000"
                    :offset="0"
                    :frozen-at="FROZEN"
                />
            </div>
            <div data-testid="kit-invite-banner-expiring">
                <InviteBanner
                    static
                    variant="incoming"
                    name="Floodlight Fan"
                    :expires-at-ms="expiresAt"
                    :offset="SERVER_OFFSET"
                    @accept="lastEvent = 'accept'"
                    @decline="lastEvent = 'decline'"
                />
            </div>
        </div>
        <div class="vs-demos-row">
            <BaseButton data-testid="kit-invite-expiring-restart" variant="secondary" size="sm" @click="restart">
                Restart the expiring banner
            </BaseButton>
            <BaseButton data-testid="kit-invite-fixed-toggle" variant="secondary" size="sm" @click="showFixed = !showFixed">
                {{ showFixed ? 'Hide' : 'Show' }} the fixed banner
            </BaseButton>
            <p class="vs-demos-text">
                Last event: <b data-testid="kit-invite-event">{{ lastEvent }}</b>
            </p>
        </div>
        <div data-testid="kit-invite-banner-fixed">
            <InviteBanner
                v-if="showFixed"
                variant="incoming"
                name="Floodlight Fan"
                :expires-at-ms="FROZEN + 15_000"
                :offset="0"
                :frozen-at="FROZEN"
            />
        </div>

        <h3 class="vs-demos-sub t-display">VersusIntro</h3>
        <div class="vs-demos-row" data-testid="kit-versus-intro">
            <BaseButton data-testid="kit-versus-intro-play" variant="secondary" size="sm" @click="playIntro">Play VS intro</BaseButton>
            <p class="vs-demos-text">
                State: <b data-testid="kit-versus-intro-state">{{ intro }}</b>, after
                <b data-testid="kit-versus-intro-ms">{{ introMs }}</b> ms, done events:
                <b data-testid="kit-versus-intro-done-count">{{ introDone }}</b>
            </p>
        </div>
        <VersusIntro v-if="intro === 'playing'" me="Floodlight Fan" opponent="Rival Rob" @done="onIntroDone" />

        <h3 class="vs-demos-sub t-display">VersusNotice</h3>
        <div class="vs-demos-stack">
            <div class="vs-demos-line" data-testid="kit-versus-notice-away">
                <VersusNotice kind="away" name="Rival Rob" :until-ms="FROZEN + 27_000" :offset="0" :frozen-at="FROZEN" />
            </div>
            <div class="vs-demos-line" data-testid="kit-versus-notice-deadline-waiting">
                <VersusNotice
                    kind="deadline"
                    role="waiting"
                    name="Rival Rob"
                    :until-ms="FROZEN + 118_000"
                    :offset="0"
                    :frozen-at="FROZEN"
                />
            </div>
            <div class="vs-demos-line" data-testid="kit-versus-notice-deadline-playing">
                <VersusNotice
                    kind="deadline"
                    role="playing"
                    name="Rival Rob"
                    :until-ms="FROZEN + 118_000"
                    :offset="0"
                    :frozen-at="FROZEN"
                />
            </div>
            <div class="vs-demos-line" data-testid="kit-versus-notice-deadline-ticking">
                <VersusNotice kind="deadline" role="waiting" name="Rival Rob" :until-ms="tickingUntil" :offset="SERVER_OFFSET" />
            </div>
            <div class="vs-demos-line" data-testid="kit-versus-notice-expired">
                <VersusNotice kind="deadline" role="waiting" name="Rival Rob" :until-ms="expiredUntil" :offset="0" />
            </div>
        </div>
    </section>
</template>

<style scoped>
@layer kit {
    .vs-demos {
        display: grid;
        gap: 12px;
        min-width: 0;
    }

    .vs-demos-title {
        margin: 0;
        font-size: var(--fs-28);
    }

    .vs-demos-sub {
        margin: 16px 0 0;
        font-size: var(--fs-20);
        color: var(--c-mute);
    }

    .vs-demos-row {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 12px;
        min-width: 0;
    }

    .vs-demos-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
        gap: 12px;
        justify-items: start;
    }

    .vs-demos-stack {
        display: grid;
        gap: 12px;
        max-width: 560px;
    }

    .vs-demos-narrow {
        max-width: 240px;
    }

    /* A stand-in for MatchShell's banner plate, which the notice takes its size and colours from. */
    .vs-demos-line {
        width: fit-content;
        max-width: 100%;
        padding: 6px 10px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-chip);
        background: var(--c-night-2);
        font: 600 var(--fs-14) / 1.25 var(--font-text);
    }

    .vs-demos-text {
        margin: 0;
        color: var(--c-mute);
    }

    .vs-demos-text b {
        color: var(--c-chalk);
    }
}
</style>
