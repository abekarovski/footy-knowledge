<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import { useConfirm } from '../../stores/confirm';
import { useGame } from '../../stores/game';
import type { AssociationsView, Letter, RoundBase } from '../../types';
import StatusBox from '../StatusBox.vue';

const props = defineProps<{ round: RoundBase<AssociationsView> }>();
const emit = defineEmits<{ next: [tab: number] }>();

type Target = Letter | 'F';

const store = useGame();
const confirm = useConfirm();
const view = computed(() => props.round.view);
const done = computed(() => view.value.done);
const sel = ref<Target | null>(null);
const guess = ref('');
const error = ref('');
const flash = ref<{ t: Target; ok: boolean } | null>(null);
const fresh = ref<Set<string>>(new Set());
const inputEl = ref<HTMLInputElement | null>(null);

const col = (c: Letter) => view.value.columns.find((x) => x.letter === c)!;
const fieldText = (id: string) => view.value.fields.find((f) => f.id === id)?.text;

/** Field ids whose text is visible: opened, or in a solved or revealed column. */
function visible(): Set<string> {
    const s = new Set(view.value.fields.map((f) => f.id));
    for (const c of view.value.columns) if (c.solved) for (let i = 1; i <= 4; i++) s.add(c.letter + i);
    return s;
}

function tileText(c: Letter, i: number): string | undefined {
    const column = col(c);
    return column.solved ? column.clues?.[i - 1] : fieldText(c + i);
}

function fx(t: Target): string {
    return flash.value?.t === t ? (flash.value.ok ? ' pop' : ' shake') : '';
}

async function run(path: string, data: Record<string, unknown> = {}): Promise<boolean> {
    const before = visible();
    const r = await store.act(path, data);
    if (!r.ok) {
        error.value = r.message;
        return false;
    }
    error.value = '';
    const after = visible();
    fresh.value = new Set([...after].filter((id) => !before.has(id)));
    return true;
}

async function open(id: string): Promise<void> {
    flash.value = null;
    await run('associations/open', { field: id });
}

async function choose(t: Target): Promise<void> {
    if (done.value || (t !== 'F' && col(t).solved)) return;
    sel.value = t;
    guess.value = '';
    error.value = '';
    await nextTick();
    inputEl.value?.focus();
}

async function submit(): Promise<void> {
    const t = sel.value;
    if (!t || !guess.value.trim() || store.busy) return;
    const pointsBefore = view.value.points;
    flash.value = null;
    const ok = await run('associations/guess', { target: t, guess: guess.value });
    if (!ok) return;
    sel.value = null;
    guess.value = '';
    flash.value = { t, ok: view.value.points > pointsBefore };
}

async function giveUp(): Promise<void> {
    if (await confirm.ask('Reveal every answer in this round? Unsolved parts score nothing.', 'Reveal answers')) {
        sel.value = null;
        flash.value = null;
        await run('associations/give-up');
    }
}

const unsolved = computed(() => view.value.columns.filter((c) => !c.solved).map((c) => c.letter));
const hint = computed(() => {
    const w = view.value.worth ?? {};
    const parts = unsolved.value.map((c) => `${c} ${w[c]}`);
    return `Worth now: ${parts.join(' · ')}${parts.length ? ' · ' : ''}final ${w.F}`;
});
const rows = [1, 2, 3, 4];
</script>

<template>
    <StatusBox
        v-if="done"
        :head="view.final.result === 'ok' ? `Solved, ${view.points} points` : `Revealed, ${view.points} points`"
        end
    >
        <template #buttons>
            <button class="primary" @click="emit('next', 5)">See your result</button>
        </template>
        {{ view.message }}
    </StatusBox>
    <StatusBox v-else :head="`${view.points} points so far`">
        {{ error ? error + ' ' : view.message ? view.message + ' ' : '' }}Open any field, or tap A, B, C, D or the final answer to guess.
    </StatusBox>

    <div class="brd grid">
        <template v-for="i in rows" :key="`top${i}`">
            <template v-for="c in (['A', 'B'] as Letter[])" :key="c + i">
                <div
                    v-if="tileText(c, i) !== undefined"
                    class="f open"
                    :class="[col(c).solved ?? '', { flip: fresh.has(c + i) }]"
                    :data-testid="`field-${c}${i}`"
                >
                    {{ tileText(c, i) }}
                </div>
                <button v-else class="f" :aria-label="`Open field ${c}${i}`" :data-testid="`field-${c}${i}`" :disabled="store.busy || done" @click="open(c + i)">{{ c }}{{ i }}</button>
            </template>
        </template>
        <template v-for="c in (['A', 'B'] as Letter[])" :key="`sol${c}`">
            <div v-if="col(c).solved" :class="`sol ${col(c).solved}${fx(c)}`">{{ col(c).solution }}</div>
            <button v-else :class="`sol${sel === c ? ' sel' : ''}${fx(c)}`" :aria-label="`Guess column ${c}`" @click="choose(c)">{{ c }}</button>
        </template>
        <form v-if="sel === 'A' || sel === 'B'" class="form" @submit.prevent="submit">
            <label for="asin">Column {{ sel }}</label>
            <div class="row">
                <input id="asin" ref="inputEl" v-model="guess" autocomplete="off" autocorrect="off" spellcheck="false" enterkeyhint="go" maxlength="60" />
                <button class="primary" type="submit" :disabled="store.busy">Guess</button>
                <button type="button" @click="sel = null">Cancel</button>
            </div>
        </form>
        <div v-if="done" :class="`fin ${view.final.result}${fx('F')}`" data-testid="association-final">{{ view.final.connection }}</div>
        <button v-else :class="`fin${sel === 'F' ? ' sel' : ''}${fx('F')}`" @click="choose('F')">Final answer</button>
        <form v-if="sel === 'F'" class="form" @submit.prevent="submit">
            <label for="asin">Final answer: what links all four?</label>
            <div class="row">
                <input id="asin" ref="inputEl" v-model="guess" autocomplete="off" autocorrect="off" spellcheck="false" enterkeyhint="go" maxlength="60" />
                <button class="primary" type="submit" :disabled="store.busy">Guess</button>
                <button type="button" @click="sel = null">Cancel</button>
            </div>
        </form>
        <template v-for="c in (['C', 'D'] as Letter[])" :key="`sol${c}`">
            <div v-if="col(c).solved" :class="`sol ${col(c).solved}${fx(c)}`">{{ col(c).solution }}</div>
            <button v-else :class="`sol${sel === c ? ' sel' : ''}${fx(c)}`" :aria-label="`Guess column ${c}`" @click="choose(c)">{{ c }}</button>
        </template>
        <form v-if="sel === 'C' || sel === 'D'" class="form" @submit.prevent="submit">
            <label for="asin">Column {{ sel }}</label>
            <div class="row">
                <input id="asin" ref="inputEl" v-model="guess" autocomplete="off" autocorrect="off" spellcheck="false" enterkeyhint="go" maxlength="60" />
                <button class="primary" type="submit" :disabled="store.busy">Guess</button>
                <button type="button" @click="sel = null">Cancel</button>
            </div>
        </form>
        <template v-for="i in [4, 3, 2, 1]" :key="`bot${i}`">
            <template v-for="c in (['C', 'D'] as Letter[])" :key="c + i">
                <div
                    v-if="tileText(c, i) !== undefined"
                    class="f open"
                    :class="[col(c).solved ?? '', { flip: fresh.has(c + i) }]"
                    :data-testid="`field-${c}${i}`"
                >
                    {{ tileText(c, i) }}
                </div>
                <button v-else class="f" :aria-label="`Open field ${c}${i}`" :data-testid="`field-${c}${i}`" :disabled="store.busy || done" @click="open(c + i)">{{ c }}{{ i }}</button>
            </template>
        </template>
    </div>
    <p v-if="!done" class="hint">{{ hint }}</p>
    <ul v-if="view.tried.length" class="tried">
        <li v-for="(x, k) in view.tried" :key="k" data-testid="tried">{{ x.target === 'F' ? 'Final' : x.target }}: <s>{{ x.guess }}</s></li>
    </ul>
    <p v-if="!done" class="center" style="margin-top: 12px">
        <button class="link" @click="giveUp">Give up and reveal the answers</button>
    </p>
</template>
