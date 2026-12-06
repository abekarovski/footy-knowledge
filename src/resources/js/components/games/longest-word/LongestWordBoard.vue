<script setup lang="ts">
import { useMediaQuery, useWindowSize } from '@vueuse/core';
import { computed, nextTick, onBeforeUnmount, ref, useTemplateRef, watch } from 'vue';
import { api, errorMessage, status } from '../../../api';
import { useTicker } from '../../../composables/ticker';
import { push } from '../../../composables/toasts';
import AnswerSheet from '../../../kit/AnswerSheet.vue';
import { useReportSubject } from '../../../kit/report';
import RoundResult from '../../../kit/RoundResult.vue';
import TimerRing from '../../../kit/TimerRing.vue';
import { useGame, type TabKey } from '../../../stores/game';
import type { LongestWordView, RoundBase } from '../../../types';
import BaseButton from '../../../ui/BaseButton.vue';
import { nextLabel, nextRound } from '../registry';
import Rack from './Rack.vue';
import WordSlots from './WordSlots.vue';

// The Longest Word board: the ring clock on top, the word slots, and the rack of 12 letters at the bottom of the
// stage. Everything else sits in the dock (teleported): the round result, Stop / Delete, Clear, No word / Next, and
// the "Your word" input with Check and Lock. The clock and the reveal run on server time (the ticker
// plus the game's offset); a reveal step also sets its own timer for the exact 250 ms mark, so a letter lands on
// the server's rhythm and not on the next 90 ms tick. State first: a tap changes the word at once, the letter's
// flight (transform only) runs on top and never blocks the next tap.

const props = defineProps<{ round: RoundBase<LongestWordView> }>();
const emit = defineEmits<{ next: [key: TabKey] }>();

const store = useGame();
const tick = useTicker();
const reducedMotion = useMediaQuery('(prefers-reduced-motion: reduce)');
const { height } = useWindowSize();

const REVEAL_MS = 250;
const LETTERS = 12;
const SECONDS = 60;
const AZ = 'ABCDEFGHIJKLMNOPRSTUVZ';

const input = ref('');
const stopping = ref(false);
const checking = ref(false);
let autoSent = false;

const rackEl = useTemplateRef<InstanceType<typeof Rack>>('rack');
const slotsEl = useTemplateRef<InstanceType<typeof WordSlots>>('slots');
const sheet = useTemplateRef<InstanceType<typeof AnswerSheet>>('sheet');

const view = computed(() => props.round.view);
const bag = computed(() => view.value.bag ?? []);

/** Bumped by the reveal timer, so a letter lands at its mark and not at the next ticker beat. */
const mark = ref(0);
const serverNow = computed(() => {
    void tick.value;
    void mark.value;
    return store.serverNow();
});

/** Letters landed so far: one every 250 ms after Stop, all 12 once the reveal is over. */
const got = computed(() => {
    const v = view.value;
    if (v.phase === 'pick' || v.stopped_at === null) return 0;
    if (v.phase === 'done') return LETTERS;
    return Math.max(0, Math.min(LETTERS, Math.floor((serverNow.value - v.stopped_at) / REVEAL_MS)));
});
const revealing = computed(() => (view.value.phase === 'pick' && stopping.value) || (view.value.phase === 'play' && got.value < LETTERS));
const playing = computed(() => view.value.phase === 'play' && got.value >= LETTERS);
const phase = computed<'pick' | 'reveal' | 'play' | 'done'>(() => {
    if (view.value.phase === 'done') return 'done';
    if (playing.value) return 'play';
    return revealing.value ? 'reveal' : 'pick';
});

/** The seconds left of the 60, fractions kept for the ring (the clock starts when the last letter has landed). */
const remaining = computed(() => {
    const ends = view.value.play_ends_at;
    if (ends === null) return SECONDS;
    return Math.max(0, (ends - serverNow.value) / 1000);
});

// The next letter's mark: a timer to the exact moment the server's 250 ms count reaches the next letter.
let markTimer: number | undefined;
watch(
    [() => view.value.stopped_at, got, () => view.value.phase],
    ([stoppedAt, landed, p]) => {
        window.clearTimeout(markTimer);
        if (p !== 'play' || stoppedAt === null || landed >= LETTERS) return;
        const wait = stoppedAt + (landed + 1) * REVEAL_MS - serverNow.value;
        markTimer = window.setTimeout(() => (mark.value += 1), Math.max(0, wait));
    },
    { immediate: true },
);
onBeforeUnmount(() => window.clearTimeout(markTimer));

/** The spinning tile's letter: a new one every ticker beat, none under reduced motion. */
const spinLetter = computed(() => {
    void tick.value;
    return reducedMotion.value ? '?' : AZ[Math.floor(Math.random() * AZ.length)];
});

const clean = (v: string) => v.toUpperCase().replace(/[^A-Z]/g, '');
function canMake(w: string, letters: readonly string[]): boolean {
    const b = letters.slice();
    for (const ch of w) {
        const i = b.indexOf(ch);
        if (i < 0) return false;
        b.splice(i, 1);
    }
    return true;
}

const word = computed(() => clean(input.value));
/** The rack tile behind each letter of the word (-1: no tile makes it). A tapped tile stays the one that is used. */
const tiles = ref<number[]>([]);

function assign(w: string): number[] {
    const out: number[] = [];
    const taken = new Set<number>();
    for (let k = 0; k < w.length; k++) {
        const kept = tiles.value[k];
        if (kept !== undefined && kept >= 0 && bag.value[kept] === w[k] && !taken.has(kept)) {
            out.push(kept);
            taken.add(kept);
            continue;
        }
        const free = bag.value.findIndex((c, i) => c === w[k] && !taken.has(i));
        out.push(free);
        if (free >= 0) taken.add(free);
    }
    return out;
}

// Typing changes the word without a tap: give every letter a tile again (tapped ones keep theirs).
watch(
    word,
    (w) => {
        const next = assign(w);
        if (next.length !== tiles.value.length || next.some((t, k) => t !== tiles.value[k])) tiles.value = next;
    },
    { flush: 'sync' },
);

const used = computed(() => new Set(tiles.value.filter((t) => t >= 0)));
const letters = computed(() => [...word.value]);
const onBoard = computed(() => tiles.value.map((t) => t >= 0));

// Flights: a letter travels from where it was tapped to where it lands, by transform; under reduced motion it fades.
function ease(): string {
    return getComputedStyle(document.documentElement).getPropertyValue('--ease-spring').trim() || 'cubic-bezier(0.2, 0.8, 0.2, 1)';
}

function fly(target: HTMLElement | null | undefined, from: DOMRect | undefined): void {
    if (!target || !from || typeof target.animate !== 'function') return;
    if (reducedMotion.value) {
        target.animate([{ opacity: 0 }, { opacity: 1 }], { duration: 120, easing: 'linear' });
        return;
    }
    const to = target.getBoundingClientRect();
    target.animate(
        [{ transform: `translate(${from.left - to.left}px, ${from.top - to.top}px)` }, { transform: 'translate(0px, 0px)' }],
        { duration: 260, easing: ease() },
    );
}

function tap(i: number): void {
    if (!playing.value || used.value.has(i) || word.value.length >= LETTERS) return;
    const from = rackEl.value?.el(i)?.getBoundingClientRect();
    const k = word.value.length;
    tiles.value = [...tiles.value, i];
    input.value = word.value + bag.value[i];
    void nextTick(() => fly(slotsEl.value?.el(k), from));
}

function remove(k: number): void {
    if (!playing.value) return;
    const from = slotsEl.value?.el(k)?.getBoundingClientRect();
    const tile = tiles.value[k];
    const w = word.value;
    tiles.value = tiles.value.filter((_, j) => j !== k);
    input.value = w.slice(0, k) + w.slice(k + 1);
    if (tile >= 0) void nextTick(() => fly(rackEl.value?.el(tile), from));
}

function del(all: boolean): void {
    input.value = all ? '' : word.value.slice(0, -1);
}

async function focus(): Promise<void> {
    await nextTick();
    sheet.value?.focus();
}

async function stop(): Promise<void> {
    stopping.value = true;
    await store.act('longest-word/stop', {}, 'stop');
    stopping.value = false;
}

async function finish(w: string | null, pending: string): Promise<void> {
    const r = await store.act('longest-word/submit', { word: w }, pending);
    if (!r.ok) await focus();
}

async function submit(): Promise<void> {
    const w = word.value;
    if (!playing.value || !w || store.busy) return;
    if (!canMake(w, bag.value)) {
        push('That word uses letters that aren’t on the board.', 'error');
        await focus();
        return;
    }
    await finish(w, 'lock');
}

/** Check: reads only. The server says whether the word is in the list; the board's letters are checked here first. */
async function check(): Promise<void> {
    const w = word.value;
    if (!playing.value || !w || checking.value || store.busy || !store.game) return;
    if (!canMake(w, bag.value)) {
        push('Not on the board.', 'error');
        return;
    }
    checking.value = true;
    try {
        const { data } = await api.post<{ ok: boolean; reason: 'board' | 'list' | null }>(`/games/${store.game.id}/longest-word/check`, {
            word: w,
        });
        if (data.ok) push('On the board and in the list.', 'success');
        else if (data.reason === 'board') push('Not on the board.', 'error');
        else push('Not in the word list.', 'error');
    } catch (e) {
        const code = status(e);
        if (code === 409) {
            push(errorMessage(e), 'error');
            await store.reload().catch(() => undefined);
        } else if (code === 429) {
            push('Too many checks. Wait a moment.', 'error');
        } else if (code !== 401) {
            push(errorMessage(e), 'error');
        }
    } finally {
        checking.value = false;
    }
}

// Time up locks what is typed when its letters are on the board, else nothing. The 3 s of grace after the clock
// belong to the server (config game.longest_word.grace_seconds); the board sends as soon as the clock is out.
watch(
    () => remaining.value <= 0,
    (over) => {
        if (over && playing.value && !autoSent) {
            autoSent = true;
            const w = word.value;
            void finish(w && canMake(w, bag.value) ? w : null, 'time-up');
        }
    },
);

const scored = computed(() => props.round.score);
const note = computed(() => {
    const v = view.value;
    const w = v.word ?? '';
    if (!w) return 'No word';
    if (!v.letters_ok) return 'Uses letters that aren’t on the board';
    if (v.in_dictionary) return 'Football word';
    return v.accepted ? 'Counted by you' : 'Not in the football list';
});

async function toggleAccept(): Promise<void> {
    await store.act('longest-word/accept', { accept: !view.value.accepted }, 'accept');
}

// A report is about the word on screen: the player's, else the computer's once shown, else the round. With both on
// screen and different, the player picks which one (theirs first).
useReportSubject(() => {
    const own = view.value.word;
    const computer = view.value.computer_word;
    const w = own || computer || '-';
    return {
        round: 'longest_word',
        target: `word:${w}`,
        about: w === '-' ? 'this round' : `the word ${w}`,
        choices:
            own && computer && own !== computer
                ? [
                      { target: `word:${own}`, about: `the word ${own}`, label: `Your word: ${own}` },
                      { target: `word:${computer}`, about: `the word ${computer}`, label: `The computer’s word: ${computer}` },
                  ]
                : [],
    };
});

const ringSize = computed(() => (height.value < 700 ? 68 : 88));
</script>

<template>
    <div class="lw" data-testid="longest-word">
        <div class="lw-top">
            <TimerRing v-if="phase !== 'done'" kit="longest-word" :remaining="remaining" :seconds="SECONDS" :size="ringSize" />
            <div v-else class="lw-words">
                <div class="lw-word">
                    <b class="lw-word-text t-display" data-testid="your-word">{{ view.word || '—' }}</b>
                    <span class="lw-word-pts t-number">{{ scored ? `+${scored}` : '0' }}</span>
                    <small class="lw-word-note">Your word · {{ (view.word ?? '').length }} letters · {{ note }}</small>
                    <BaseButton
                        v-if="view.word && view.letters_ok && !view.in_dictionary"
                        class="lw-word-accept"
                        variant="secondary"
                        size="sm"
                        :busy="store.pending === 'accept'"
                        :disabled="store.busy && store.pending !== 'accept'"
                        @click="toggleAccept"
                    >
                        {{ view.accepted ? 'Don’t count it' : 'It’s a football word, count it' }}
                    </BaseButton>
                </div>
                <div class="lw-word lw-word--computer">
                    <b class="lw-word-text t-display" data-testid="computer-word">{{ view.computer_word || '—' }}</b>
                    <span class="lw-word-pts t-number"></span>
                    <small class="lw-word-note">The computer’s word · {{ (view.computer_word ?? '').length }} letters</small>
                </div>
            </div>
        </div>

        <WordSlots v-if="phase !== 'done'" ref="slots" :letters="letters" :on-board="onBoard" @remove="remove" />

        <Rack ref="rack" class="lw-rack-end" :letters="bag" :phase="phase" :got="got" :used="used" :spin="spinLetter" @tap="tap" />
    </div>

    <Teleport v-if="phase === 'done'" to="#dock-status" defer>
        <RoundResult
            :head="scored ? `+${scored} points` : 'No points'"
            :detail="scored ? 'Nice one.' : 'Better luck in the next round.'"
            kit="--kit-longest-word"
        >
            <template #actions>
                <BaseButton @click="emit('next', nextRound(store.game, 'longest_word'))">{{ nextLabel(store.game, 'longest_word') }}</BaseButton>
            </template>
        </RoundResult>
    </Teleport>

    <Teleport v-if="phase === 'pick' || phase === 'reveal'" to="#dock-action" defer>
        <BaseButton :busy="stopping" :disabled="revealing && !stopping" @click="stop">Stop</BaseButton>
    </Teleport>
    <Teleport v-else-if="phase === 'play'" to="#dock-action" defer>
        <BaseButton variant="secondary" :disabled="store.busy" @click="del(false)">Delete</BaseButton>
        <BaseButton variant="secondary" :disabled="store.busy" @click="del(true)">Clear</BaseButton>
        <BaseButton variant="secondary" :busy="store.pending === 'no-word'" :disabled="store.busy && store.pending !== 'no-word'" @click="finish(null, 'no-word')">
            No word
        </BaseButton>
    </Teleport>

    <Teleport v-if="phase === 'play'" to="#dock-input" defer>
        <AnswerSheet
            ref="sheet"
            v-model="input"
            label="Your word"
            submit-label="Lock"
            check-label="Check"
            :checking="checking"
            :check-disabled="!word || store.busy"
            :busy="store.pending === 'lock'"
            :maxlength="LETTERS"
            :autofocus="false"
            autocapitalize="characters"
            @submit="submit"
            @check="check"
        />
    </Teleport>
</template>

<style scoped>
@layer game {
    /* Ring, slots and rack in one column that fills the stage: the rack sits at the bottom. */
    .lw {
        display: flex;
        flex-direction: column;
        gap: 12px;
        min-height: 100cqh;
    }

    .lw-top {
        display: grid;
        place-items: center;
        min-height: 68px;
    }

    .lw-rack-end {
        margin-top: auto;
    }

    .lw-words {
        display: grid;
        gap: 10px;
        width: 100%;
    }

    .lw-word {
        display: grid;
        grid-template-columns: minmax(0, 1fr) auto;
        align-items: baseline;
        gap: 2px 12px;
        padding: 10px 14px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
    }

    .lw-word--computer {
        border-style: dashed;
    }

    .lw-word-text {
        font-size: var(--fs-28);
        overflow-wrap: anywhere;
    }

    .lw-word-pts {
        color: var(--kit);
        font-size: var(--fs-28);
    }

    .lw-word-note {
        grid-column: 1 / -1;
        color: var(--c-mute);
        font-size: var(--fs-14);
    }

    .lw-word-accept {
        grid-column: 1 / -1;
        justify-self: start;
        margin-top: 6px;
    }
}
</style>
