<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { useTicker } from '../../composables/ticker';
import { useGame } from '../../stores/game';
import type { LongestWordView, RoundBase } from '../../types';
import ReportProblem from '../ReportProblem.vue';
import StatusBox from '../StatusBox.vue';

const props = defineProps<{ round: RoundBase<LongestWordView> }>();
const emit = defineEmits<{ next: [tab: number] }>();

const store = useGame();
const tick = useTicker();
const REVEAL_MS = 250;
const LETTERS = 12;
const SECONDS = 60;
const AZ = 'ABCDEFGHIJKLMNOPRSTUVZ';

const input = ref('');
const msg = ref('');
const inputEl = ref<HTMLInputElement | null>(null);
const stopping = ref(false);
let autoSent = false;

const view = computed(() => props.round.view);
const bag = computed(() => view.value.bag ?? []);
const serverNow = computed(() => tick.value + store.offset);

/** Letters landed so far: one every 250 ms after Stop, all 12 once the reveal is over. */
const got = computed(() => {
    const v = view.value;
    if (v.phase === 'pick' || v.stopped_at === null) return 0;
    if (v.phase === 'done') return LETTERS;
    return Math.min(LETTERS, Math.floor((serverNow.value - v.stopped_at) / REVEAL_MS));
});
const revealing = computed(() => (view.value.phase === 'pick' && stopping.value) || (view.value.phase === 'play' && got.value < LETTERS));
const playing = computed(() => view.value.phase === 'play' && got.value >= LETTERS);
const left = computed(() => {
    const ends = view.value.play_ends_at;
    if (ends === null) return SECONDS;
    const t0 = ends - SECONDS * 1000;
    return Math.max(0, SECONDS - Math.floor((serverNow.value - t0) / 1000));
});
const spinLetter = computed(() => (tick.value, AZ[Math.floor(Math.random() * AZ.length)]));

const clean = (v: string) => v.toUpperCase().replace(/[^A-Z]/g, '');
function canMake(w: string, letters: string[]): boolean {
    const b = letters.slice();
    for (const ch of w) {
        const i = b.indexOf(ch);
        if (i < 0) return false;
        b.splice(i, 1);
    }
    return true;
}

/** Board positions the typed word uses (each letter takes the first free tile with it). */
const used = computed(() => {
    const free = bag.value.map((c, i) => [c, i] as const);
    const set = new Set<number>();
    for (const ch of clean(input.value)) {
        const k = free.findIndex((x) => x[0] === ch);
        if (k < 0) continue;
        set.add(free[k][1]);
        free.splice(k, 1);
    }
    return set;
});

async function stop(): Promise<void> {
    stopping.value = true;
    const r = await store.act('longest-word/stop');
    stopping.value = false;
    if (!r.ok) msg.value = r.message;
}

async function finish(word: string | null): Promise<void> {
    const r = await store.act('longest-word/submit', { word });
    if (r.ok) {
        msg.value = '';
    } else {
        msg.value = r.message;
        await focus();
    }
}

async function submit(): Promise<void> {
    const w = clean(input.value);
    if (!playing.value || !w || store.busy) return;
    if (!canMake(w, bag.value)) {
        msg.value = 'That word uses letters that aren’t on the board.';
        await focus();
        return;
    }
    await finish(w);
}

function tap(i: number): void {
    if (!playing.value) return;
    const c = bag.value[i];
    let w = clean(input.value);
    if (used.value.has(i)) {
        const k = w.lastIndexOf(c);
        if (k >= 0) w = w.slice(0, k) + w.slice(k + 1);
    } else if (w.length < LETTERS) {
        w += c;
    }
    input.value = w;
}

function del(all: boolean): void {
    input.value = all ? '' : input.value.slice(0, -1);
}

async function focus(): Promise<void> {
    await nextTick();
    inputEl.value?.focus();
}

// Time up locks in what is typed when its letters are on the board, else nothing.
watch(left, (l) => {
    if (playing.value && l === 0 && !autoSent) {
        autoSent = true;
        const w = clean(input.value);
        void finish(w && canMake(w, bag.value) ? w : null);
    }
});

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
    const r = await store.act('longest-word/accept', { accept: !view.value.accepted });
    if (!r.ok) msg.value = r.message;
}

/** The word on screen for a report: the player's, else the computer's once shown. */
const reportWord = computed(() => view.value.word || view.value.computer_word || '-');
/** With both words on screen (and different), the player picks which one the report is about. */
const reportChoices = computed(() => {
    const own = view.value.word;
    const computer = view.value.computer_word;
    if (!own || !computer || own === computer) return [];
    return [
        { target: `word:${own}`, about: `the word ${own}`, label: `Your word: ${own}` },
        { target: `word:${computer}`, about: `the word ${computer}`, label: `The computer’s word: ${computer}` },
    ];
});
</script>

<template>
    <StatusBox v-if="view.phase !== 'done' && !playing" :head="revealing ? 'Stopping the letters…' : 'Pick the letters'">
        <template #buttons>
            <button class="primary" :disabled="revealing || store.busy" @click="stop">Stop</button>
        </template>
        <template v-if="revealing">{{ LETTERS - got }} to go. The clock starts when the last one lands.</template>
        <template v-else>Tap Stop once and the letters lock in one by one. Then the 60-second clock starts.</template>
    </StatusBox>
    <StatusBox v-else-if="playing" head="Make your word">
        <template #buttons>
            <button :disabled="store.busy" @click="finish(null)">No word</button>
        </template>
        Tap the letters or type to make a footballer, club or football word. Tap a lit letter to take it back.
    </StatusBox>
    <StatusBox v-else :head="scored ? `+${scored} points` : 'No points'" end>
        <template #buttons>
            <button class="primary" @click="emit('next', 1)">Next: Connections</button>
        </template>
        {{ scored ? 'Nice one.' : 'Better luck in the next round.' }}
    </StatusBox>

    <div class="brd">
        <div class="letters">
            <template v-for="i in LETTERS" :key="i">
                <button
                    v-if="playing"
                    type="button"
                    class="lt"
                    :class="{ used: used.has(i - 1) }"
                    :aria-label="`Letter ${bag[i - 1]}`"
                    @click="tap(i - 1)"
                >
                    {{ bag[i - 1] }}
                </button>
                <div v-else-if="i - 1 < got" class="lt" :class="{ pop: revealing && i === got }">{{ bag[i - 1] }}</div>
                <div v-else-if="revealing && i - 1 === got" class="lt spin">{{ spinLetter }}</div>
                <div v-else-if="view.phase === 'pick' && i - 1 === got" class="lt spin">{{ spinLetter }}</div>
                <div v-else class="lt off">?</div>
            </template>
        </div>
        <template v-if="playing">
            <p class="clock" :class="{ low: left <= 10 }">{{ left }}</p>
            <form class="form" @submit.prevent="submit">
                <label for="slin">Your word</label>
                <div class="row">
                    <input
                        id="slin"
                        ref="inputEl"
                        v-model="input"
                        autocomplete="off"
                        autocorrect="off"
                        autocapitalize="characters"
                        spellcheck="false"
                        maxlength="12"
                    />
                    <button class="primary" type="submit" :disabled="store.busy">Lock in</button>
                </div>
                <div class="row" style="margin-top: 8px">
                    <button type="button" style="flex: 1" @click="del(false)">Delete</button>
                    <button type="button" style="flex: 1" @click="del(true)">Clear</button>
                </div>
                <p v-if="msg" class="err">{{ msg }}</p>
            </form>
        </template>
    </div>
    <p v-if="msg && !playing" class="hint">{{ msg }}</p>

    <div v-if="view.phase === 'done'" class="words">
        <div class="wd">
            <b>{{ view.word || '—' }}</b>
            <span class="pts">{{ scored ? `+${scored}` : '0' }}</span>
            <small>Your word · {{ (view.word ?? '').length }} letters · {{ note }}</small>
            <div v-if="view.word && view.letters_ok && !view.in_dictionary" class="acc">
                <button :disabled="store.busy" @click="toggleAccept">
                    {{ view.accepted ? 'Don’t count it' : 'It’s a football word, count it' }}
                </button>
            </div>
        </div>
        <div class="wd pc">
            <b>{{ view.computer_word || '—' }}</b>
            <span class="pts"></span>
            <small>The computer’s word · {{ (view.computer_word ?? '').length }} letters</small>
        </div>
    </div>
    <ReportProblem
        round="longest_word"
        :target="`word:${reportWord}`"
        :about="reportWord === '-' ? 'this round' : `the word ${reportWord}`"
        :choices="reportChoices"
    />
</template>
