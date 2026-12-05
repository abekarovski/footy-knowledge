<script setup lang="ts">
import { onBeforeUnmount, ref } from 'vue';
import ActionDock from '../../kit/ActionDock.vue';
import AnswerSheet from '../../kit/AnswerSheet.vue';
import GameStage from '../../kit/GameStage.vue';
import Tile, { type TileState } from '../../kit/Tile.vue';
import TimerRing from '../../kit/TimerRing.vue';
import BaseButton from '../../ui/BaseButton.vue';
import Chip from '../../ui/Chip.vue';

// The kit/ board parts for /dev/kit (e2e/devkit-kit-board.spec.ts and the visual baselines): Tile in every state,
// flip, shake and the checking state; TimerRing normal and urgent; a GameStage with an ActionDock in its `dock` slot,
// in a fixed frame, where a demo board teleports its status, action and inputs into the dock as the real boards do.
// Each state sits in an element with data-testid="kit-<part>-<state>".

const states: TileState[] = ['closed', 'open', 'right', 'wrong', 'missed', 'selected', 'disabled'];
const labels: Record<TileState, string> = {
    closed: 'A1',
    open: 'Modrić',
    right: 'Kroos',
    wrong: 'Pirlo',
    missed: 'Xavi',
    selected: 'Iniesta',
    disabled: 'A4',
};

// Flip: the button turns the target over (closed and open in turn); taps on the target are counted.
const flipState = ref<TileState>('closed');
const flipKey = ref(0);
const flipTaps = ref(0);
function flip(): void {
    if (flipState.value === 'closed') flipState.value = 'open';
    else {
        flipState.value = 'closed';
        flipKey.value++;
    }
}

const shakeKey = ref(0);

// Checking: a tap holds the pending state for as long as a slow answer takes, then resolves to right.
const checkState = ref<TileState>('closed');
const checkPending = ref(false);
let timer: ReturnType<typeof setTimeout> | undefined;
function check(): void {
    if (checkPending.value) return;
    checkPending.value = true;
    timer = setTimeout(() => {
        checkPending.value = false;
        checkState.value = checkState.value === 'right' ? 'closed' : 'right';
    }, 1200);
}
onBeforeUnmount(() => clearTimeout(timer));

// The stage demo: a 2 x 2 board, the dock with status, action, a row input and a sheet input.
const reserve = ref<number | null>(null);
const word = ref('');
const emitted = ref('');
const columnOpen = ref(false);
const picked = ref<string | null>(null);
const tried = ['Pirlo', 'Kroos'];
</script>

<template>
    <section class="kb-demos" data-testid="devkit-kit-board">
        <h2 class="kb-demos-title t-display">Kit: board parts</h2>

        <h3 class="kb-demos-sub t-display">Tile</h3>
        <div class="kb-demos-tiles">
            <figure v-for="s in states" :key="s" class="kb-demos-cell">
                <Tile :data-testid="`kit-tile-${s}`" :state="s" :toggle="s === 'selected'" kit="associations">
                    {{ labels[s] }}
                </Tile>
                <figcaption>{{ s }}</figcaption>
            </figure>
            <figure class="kb-demos-cell">
                <Tile data-testid="kit-tile-pending" pending kit="associations">B2</Tile>
                <figcaption>pending</figcaption>
            </figure>
            <figure class="kb-demos-cell">
                <Tile data-testid="kit-tile-static" static state="open" kit="associations">Static</Tile>
                <figcaption>static</figcaption>
            </figure>
        </div>

        <div class="kb-demos-row">
            <Tile
                data-testid="kit-tile-flip-target"
                class="kb-demos-wide"
                :state="flipState"
                :flip-key="flipKey"
                kit="connections"
                @click="flipTaps++"
            >
                {{ flipState === 'closed' ? 'C3' : 'Buffon' }}
            </Tile>
            <BaseButton data-testid="kit-tile-flip" variant="secondary" size="sm" @click="flip">Flip</BaseButton>
            <span class="kb-demos-text">Taps: <b data-testid="kit-tile-flip-count">{{ flipTaps }}</b></span>
        </div>
        <div class="kb-demos-row">
            <Tile data-testid="kit-tile-shake-target" class="kb-demos-wide" :shake-key="shakeKey" kit="connections">
                Totti
            </Tile>
            <BaseButton data-testid="kit-tile-shake" variant="secondary" size="sm" @click="shakeKey++">Shake</BaseButton>
        </div>
        <div class="kb-demos-row">
            <Tile
                data-testid="kit-tile-check"
                class="kb-demos-wide"
                :state="checkState"
                :pending="checkPending"
                kit="quickfire"
                @click="check"
            >
                Tap to check
            </Tile>
            <span class="kb-demos-text">Holds "checking" for 1.2 s, then resolves.</span>
        </div>

        <h3 class="kb-demos-sub t-display">TimerRing</h3>
        <div class="kb-demos-row">
            <TimerRing data-testid="kit-timer-normal" :remaining="41.4" kit="longest-word" />
            <TimerRing data-testid="kit-timer-urgent" :remaining="6.2" kit="longest-word" />
        </div>

        <h3 class="kb-demos-sub t-display">GameStage and ActionDock</h3>
        <div class="kb-demos-frame" data-testid="kit-stage-demo">
            <GameStage kit="associations" dock :reserve="reserve">
                <div class="kb-demos-board">
                    <Tile
                        v-for="c in ['A', 'B', 'C', 'D']"
                        :key="c"
                        :state="picked === c ? 'selected' : 'closed'"
                        toggle
                        @click="picked = picked === c ? null : c"
                    >
                        {{ c }}1
                    </Tile>
                </div>
                <Teleport to="#dock-tried" defer>
                    <Chip v-for="t in tried" :key="t" variant="wrong" struck>{{ t }}</Chip>
                </Teleport>
                <Teleport to="#dock-status" defer>
                    <p class="kb-demos-status" aria-live="polite">Tap a tile, or type a word.</p>
                </Teleport>
                <Teleport to="#dock-action" defer>
                    <BaseButton variant="secondary" size="sm" @click="columnOpen = true">Guess column A</BaseButton>
                </Teleport>
                <Teleport to="#dock-input" defer>
                    <AnswerSheet
                        v-model="word"
                        label="Your word"
                        submit-label="Lock in"
                        autocapitalize="characters"
                        :maxlength="12"
                        :autofocus="false"
                        @submit="emitted = `submit: ${$event}`"
                    />
                    <AnswerSheet
                        v-if="columnOpen"
                        label="Column A"
                        variant="sheet"
                        cancellable
                        :maxlength="60"
                        @submit="
                            emitted = `submit: ${$event}`;
                            columnOpen = false;
                        "
                        @cancel="
                            emitted = 'cancel';
                            columnOpen = false;
                        "
                    />
                </Teleport>
                <template #dock>
                    <ActionDock @reserve="reserve = $event" />
                </template>
            </GameStage>
        </div>
        <p class="kb-demos-text">Emitted: <b data-testid="kit-answer-emitted">{{ emitted }}</b></p>
    </section>
</template>

<style scoped>
@layer kit {
    .kb-demos {
        display: grid;
        gap: 12px;
    }

    .kb-demos-title {
        margin: 0;
        font-size: var(--fs-28);
    }

    .kb-demos-sub {
        margin: 16px 0 0;
        font-size: var(--fs-20);
        color: var(--c-mute);
    }

    .kb-demos-tiles {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(104px, 1fr));
        gap: 12px;
    }

    .kb-demos-cell {
        display: grid;
        gap: 6px;
        margin: 0;
    }

    .kb-demos-cell figcaption,
    .kb-demos-text {
        margin: 0;
        color: var(--c-mute);
        font-size: var(--fs-14);
    }

    .kb-demos-row {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 12px;
    }

    .kb-demos-wide {
        min-width: 160px;
    }

    /* A phone-sized match screen: the stage, with the dock under the board, fills the frame. */
    .kb-demos-frame {
        display: block;
        width: min(100%, 390px);
        height: 560px;
        overflow: hidden;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
    }

    .kb-demos-board {
        display: grid;
        grid-template-columns: 1fr 1fr;
        align-content: center;
        gap: 12px;
        /* The stage's height: the board wrapper only has a minimum height, so a percentage would not resolve. */
        min-height: 100cqh;
    }

    .kb-demos-status {
        margin: 0;
        font-weight: 600;
    }
}
</style>
