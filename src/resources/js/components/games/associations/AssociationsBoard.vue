<script setup lang="ts">
import { useMediaQuery, useWindowSize } from '@vueuse/core';
import { computed, nextTick, onBeforeUnmount, reactive, ref, useId, watch } from 'vue';
import { useTriedReveal } from '../../../kit/ActionDock.vue';
import AnswerSheet from '../../../kit/AnswerSheet.vue';
import { useReportSubject } from '../../../kit/report';
import RoundResult from '../../../kit/RoundResult.vue';
import Tile, { type TileState } from '../../../kit/Tile.vue';
import { useConfirm } from '../../../stores/confirm';
import { useGame, type TabKey } from '../../../stores/game';
import type { AssociationsView, Letter, RoundBase } from '../../../types';
import BaseButton from '../../../ui/BaseButton.vue';
import Chip from '../../../ui/Chip.vue';
import RoundClock from '../RoundClock.vue';
import { nextLabel, nextRound } from '../registry';

// The Associations board: A and B over C and D with the final answer in the middle. The board holds only tiles. The
// result plate, the "Give up" action and the guess input are teleported into the dock (the input opens above the dock
// as a sheet, so opening it never moves a tile); tried guesses go to the side panel from 1024 px, else to the dock.
// Every move goes through the store's act() with a pending key, so the tapped tile shows "checking" while the server
// answers; taps are never held back by an animation.

const props = defineProps<{ round: RoundBase<AssociationsView> }>();
const emit = defineEmits<{ next: [key: TabKey] }>();

type Target = Letter | 'F';

/** Gap between the tiles of a solved column starting to turn over, in ms. */
const CASCADE_MS = 90;
const LETTERS: Letter[] = ['A', 'B', 'C', 'D'];

type Cell = { key: string; kind: 'field'; letter: Letter; row: number } | { key: string; kind: 'column'; letter: Letter } | { key: string; kind: 'final' };

/** The board in reading order: A and B from the top, the final in the middle, C and D (4 to 1) below it. */
const cells: Cell[] = [];
for (const row of [1, 2, 3, 4]) for (const letter of ['A', 'B'] as Letter[]) cells.push({ key: `field-${letter}${row}`, kind: 'field', letter, row });
for (const letter of ['A', 'B'] as Letter[]) cells.push({ key: `column-${letter}`, kind: 'column', letter });
cells.push({ key: 'final', kind: 'final' });
for (const letter of ['C', 'D'] as Letter[]) cells.push({ key: `column-${letter}`, kind: 'column', letter });
for (const row of [4, 3, 2, 1]) for (const letter of ['C', 'D'] as Letter[]) cells.push({ key: `field-${letter}${row}`, kind: 'field', letter, row });

const store = useGame();
const confirm = useConfirm();
const uid = useId();
const { width } = useWindowSize();
const wide = computed(() => width.value >= 1024);
const reduced = useMediaQuery('(prefers-reduced-motion: reduce)');
const revealTried = useTriedReveal();

const view = computed(() => props.round.view);

useReportSubject(() => ({ round: 'associations', target: 'round', about: 'this round' }));

const done = computed(() => view.value.done);
const sel = ref<Target | null>(null);
const guess = ref('');
const sheet = ref<InstanceType<typeof AnswerSheet> | null>(null);
const board = ref<HTMLElement | null>(null);
/** Bumped to shake a column or the final after a wrong guess. */
const shake = reactive<Record<Target, number>>({ A: 0, B: 0, C: 0, D: 0, F: 0 });
/** Bumped to turn an already open tile over again when its column is solved. */
const flipKeys = reactive<Record<string, number>>({});
/** Tiles of a just solved column that wait for their turn in the cascade. */
const held = ref<ReadonlySet<string>>(new Set());
const timers: ReturnType<typeof setTimeout>[] = [];

const col = (c: Letter) => view.value.columns.find((x) => x.letter === c)!;
const fieldText = (id: string) => view.value.fields.find((f) => f.id === id)?.text;

function isHeld(id: string): boolean {
    return held.value.has(id);
}

/** The text on a tile: its clue once opened, or its column is solved or revealed; else its name ("A1"). */
function tileText(c: Letter, row: number): string {
    const id = c + row;
    const column = col(c);
    if (column.solved && !isHeld(id)) return column.clues?.[row - 1] ?? fieldText(id) ?? id;
    return fieldText(id) ?? id;
}

function tileState(c: Letter, row: number): TileState {
    const id = c + row;
    const column = col(c);
    if (column.solved && !isHeld(id)) return column.solved === 'ok' ? 'right' : 'missed';
    if (fieldText(id) !== undefined) return 'open';
    return done.value ? 'disabled' : 'closed';
}

function isClosed(c: Letter, row: number): boolean {
    return tileState(c, row) === 'closed';
}

const worthId = (c: Target) => `${uid}-worth-${c}`;
const worth = (c: Target): number | undefined => view.value.worth?.[c];

async function run(path: string, data: Record<string, unknown>, pendingKey: string): Promise<boolean> {
    return (await store.act(path, data, pendingKey)).ok;
}

async function open(c: Letter, row: number): Promise<void> {
    const key = `field-${c}${row}`;
    if (done.value || col(c).solved || !isClosed(c, row) || store.pending === key) return;
    if (!(await run('associations/open', { field: c + row }, key))) return;
    // The opened tile may have grown below the stage's edge. Query after the tick: the clicked button is replaced by a div.
    await nextTick();
    board.value?.querySelector<HTMLElement>(`[data-testid="field-${c}${row}"]`)?.scrollIntoView({ block: 'nearest' });
}

function choose(t: Target): void {
    if (done.value || (t !== 'F' && col(t).solved)) return;
    const same = sel.value === t;
    sel.value = t;
    guess.value = '';
    if (same) sheet.value?.focus();
}

async function submit(): Promise<void> {
    const t = sel.value;
    if (!t || !guess.value.trim() || store.pending === 'guess') return;
    const pointsBefore = view.value.points;
    if (!(await run('associations/guess', { target: t, guess: guess.value }, 'guess'))) return;
    sel.value = null;
    guess.value = '';
    if (view.value.points > pointsBefore) return;
    shake[t]++;
    // The view lists the tried guesses newest first.
    revealTried('first');
}

async function giveUp(): Promise<void> {
    if (await confirm.ask('Reveal every answer in this round? Unsolved parts score nothing.', 'Reveal answers')) {
        sel.value = null;
        await run('associations/give-up', {}, 'give-up');
    }
}

function release(id: string): void {
    const rest = new Set(held.value);
    rest.delete(id);
    held.value = rest;
    // A tile that was open turns over again; a closed one turns over as it opens.
    if (fieldText(id) !== undefined) flipKeys[id] = (flipKeys[id] ?? 0) + 1;
}

/** A solved column turns its four tiles over one after the other, top to bottom on the board. */
function cascade(letter: Letter): void {
    const rows = letter === 'A' || letter === 'B' ? [1, 2, 3, 4] : [4, 3, 2, 1];
    const ids = rows.map((row) => letter + row);
    if (reduced.value) {
        ids.forEach((id) => {
            if (fieldText(id) !== undefined) flipKeys[id] = (flipKeys[id] ?? 0) + 1;
        });
        return;
    }
    held.value = new Set([...held.value, ...ids.slice(1)]);
    if (fieldText(ids[0]) !== undefined) flipKeys[ids[0]] = (flipKeys[ids[0]] ?? 0) + 1;
    ids.slice(1).forEach((id, k) => timers.push(setTimeout(() => release(id), (k + 1) * CASCADE_MS)));
}

watch(
    () => view.value.columns.map((c) => c.solved),
    (now, before) => {
        now.forEach((solved, k) => {
            if (solved && !before[k]) cascade(view.value.columns[k].letter);
        });
    },
);

onBeforeUnmount(() => timers.forEach(clearTimeout));

/** The result plate's heading, shown once the round is done. */
const head = computed(() => (view.value.final.result === 'ok' ? `Solved, ${view.value.points} points` : `Revealed, ${view.value.points} points`));
const sheetLabel = computed(() => (sel.value === 'F' ? 'Final answer: what links all four?' : `Column ${sel.value}`));
</script>

<template>
    <RoundClock :round="round" path="associations" kit="associations" />
    <div ref="board" class="assoc">
        <template v-for="cell in cells" :key="cell.key">
            <Tile
                v-if="cell.kind === 'field'"
                class="assoc-tile assoc-field"
                :data-testid="`field-${cell.letter}${cell.row}`"
                :state="tileState(cell.letter, cell.row)"
                :static="!isClosed(cell.letter, cell.row) && tileState(cell.letter, cell.row) !== 'disabled'"
                :pending="store.pending === `field-${cell.letter}${cell.row}`"
                :flip-key="flipKeys[`${cell.letter}${cell.row}`] ?? 0"
                :aria-label="isClosed(cell.letter, cell.row) ? `Open field ${cell.letter}${cell.row}` : undefined"
                @click="open(cell.letter, cell.row)"
            >
                {{ tileText(cell.letter, cell.row) }}
            </Tile>

            <template v-else-if="cell.kind === 'column'">
                <Tile
                    v-if="col(cell.letter).solved"
                    class="assoc-tile assoc-solution"
                    :state="col(cell.letter).solved === 'ok' ? 'right' : 'missed'"
                    static
                >
                    {{ col(cell.letter).solution }}
                </Tile>
                <Tile
                    v-else
                    class="assoc-tile assoc-column"
                    toggle
                    :state="sel === cell.letter ? 'selected' : done ? 'disabled' : 'closed'"
                    :shake-key="shake[cell.letter]"
                    :aria-label="`Guess column ${cell.letter}`"
                    :aria-describedby="worth(cell.letter) !== undefined ? worthId(cell.letter) : undefined"
                    @click="choose(cell.letter)"
                >
                    <span class="assoc-letter">{{ cell.letter }}</span>
                    <template v-if="worth(cell.letter) !== undefined">
                        <span class="assoc-worth" aria-hidden="true" data-testid="worth">{{ worth(cell.letter) }}</span>
                        <span :id="worthId(cell.letter)" class="sr-only">Worth {{ worth(cell.letter) }} points now</span>
                    </template>
                </Tile>
            </template>

            <Tile
                v-else-if="done"
                class="assoc-tile assoc-final"
                data-testid="association-final"
                :state="view.final.result === 'ok' ? 'right' : 'missed'"
                static
            >
                {{ view.final.connection }}
            </Tile>
            <Tile
                v-else
                class="assoc-tile assoc-final"
                toggle
                :state="sel === 'F' ? 'selected' : 'closed'"
                :shake-key="shake.F"
                aria-label="Final answer"
                :aria-describedby="worth('F') !== undefined ? worthId('F') : undefined"
                @click="choose('F')"
            >
                <span class="assoc-letter">Final answer</span>
                <template v-if="worth('F') !== undefined">
                    <span class="assoc-worth" aria-hidden="true" data-testid="worth-final">{{ worth('F') }}</span>
                    <span :id="worthId('F')" class="sr-only">Worth {{ worth('F') }} points now</span>
                </template>
            </Tile>
        </template>
    </div>

    <Teleport v-if="done" to="#dock-status" defer>
        <RoundResult :head="head" kit="--kit-associations" :detail="view.message">
            <template #actions>
                <BaseButton @click="emit('next', nextRound(store.game, 'associations'))">{{ nextLabel(store.game, 'associations') }}</BaseButton>
            </template>
        </RoundResult>
    </Teleport>

    <Teleport v-if="!done" to="#dock-action" defer>
        <BaseButton variant="ghost" @click="giveUp">Give up and reveal the answers</BaseButton>
    </Teleport>

    <Teleport v-if="sel && !done" to="#dock-input" defer>
        <AnswerSheet
            ref="sheet"
            :key="sel"
            v-model="guess"
            variant="sheet"
            :label="sheetLabel"
            submit-label="Guess"
            cancellable
            :maxlength="60"
            :busy="store.pending === 'guess'"
            @submit="submit"
            @cancel="sel = null"
        />
    </Teleport>

    <Teleport v-if="view.tried.length" :to="wide ? '#side-tried' : '#dock-tried'" defer>
        <Chip v-for="(x, k) in view.tried" :key="k" variant="wrong" data-testid="tried">{{ x.target === 'F' ? 'Final' : x.target }}: <s>{{ x.guess }}</s></Chip>
    </Teleport>
</template>

<style scoped>
@layer game {
    /* A and B over C and D. The rows share the stage's height as their minimum (11 rows: 4, A and B, the final, C and D,
       4). Lead decision 23: on a short stage the gaps tighten first (6 down to 3 px, while the rows stay 48 px), then the
       rows shrink down to 44 px. A row grows to its tallest tile, so a clue of more lines is never cut off; a board taller
       than the stage scrolls inside it and pushes the dock down (#73, #125). Nothing here depends on the guess input,
       which opens in the dock. */
    .assoc {
        --assoc-gap: clamp(3px, calc((100cqh - 11 * 48px) / 10), 6px);
        --assoc-row: clamp(44px, calc((100cqh - 10 * var(--assoc-gap)) / 11), 76px);

        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        grid-auto-rows: minmax(var(--assoc-row), auto);
        gap: var(--assoc-gap);
        align-content: start;
        width: 100%;
    }

    .assoc-tile {
        --tile-fs: var(--fs-14);

        width: 100%;
        min-height: 0;
    }

    /* Before the column and final sizes below, so those win on a wide board too. */
    @container board (min-width: 420px) {
        .assoc-tile {
            --tile-fs: var(--fs-16);
        }
    }

    .assoc-tile :deep(.kit-tile-card) {
        padding: 2px 8px;
    }

    .assoc-final {
        grid-column: 1 / -1;
    }

    .assoc-column,
    .assoc-final:not([data-state='right'], [data-state='missed']) {
        --tile-fs: var(--fs-20);
    }

    .assoc-letter {
        white-space: nowrap;
    }

    /* The worth badge: what a guess is worth now, inside the button. */
    .assoc-worth {
        display: inline-block;
        min-width: 1.8em;
        margin-left: 8px;
        padding: 2px 6px;
        border-radius: var(--r-chip);
        background: var(--kit);
        color: var(--c-night);
        font: italic 900 var(--fs-14) / 1.1 var(--font-display);
        font-variant-numeric: tabular-nums;
        text-align: center;
    }
}
</style>
