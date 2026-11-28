<script lang="ts">
/** The states of a board tile. Pending is a separate flag on top of any of them. */
export type TileState = 'closed' | 'open' | 'right' | 'wrong' | 'missed' | 'selected' | 'disabled';
</script>

<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import Icon from '../ui/Icon.vue';
import { TONE_VAR, type Tone } from '../ui/ProgressRing.vue';

// The pressable board tile: a face on a 4 px lip, like BaseButton. Pressing (:active, pure CSS, so it shows at once)
// moves the face 3 px down and squeezes the lip to 1 px. `pending` holds that pressed look with a pulsing "checking"
// veil and aria-busy until the board resolves the move. Right, wrong and missed name themselves with a word (and right
// and wrong with an icon), never with colour alone.
//
// Going from closed or selected to open, right or missed flips the tile (rotateY, both faces, 420 ms); a new
// `flipKey` flips it again, a new `shakeKey` or turning wrong shakes it. Turning wrong only shakes: a face turning on
// its flat lip while the tile shakes looks torn off it, and the shake moves face and lip together. Under reduced motion the flip is the 120 ms
// fade of base.css and the shake is off (base.css .fx-shake). Only the inner faces turn and only the root shakes; the
// button keeps its box and its clicks during every animation, and nothing turns pointer events off.

const props = withDefaults(
    defineProps<{
        state?: TileState;
        /** The move on this tile is with the server: pressed look, pulse, aria-busy. */
        pending?: boolean;
        /** A plain div that cannot be pressed (revealed content that takes no action). */
        static?: boolean;
        /** A toggle (aria-pressed true when selected, false otherwise). Selected tiles are always pressed. */
        toggle?: boolean;
        /** The game's kit colour; without it the tile takes --kit from the stage. */
        kit?: Tone;
        /** Flip when the tile is revealed. */
        flipOnReveal?: boolean;
        /** Change it to flip the tile again. */
        flipKey?: number;
        /** Change it to shake the tile. */
        shakeKey?: number;
        /** The words that name right, wrong and missed. */
        rightText?: string;
        wrongText?: string;
        missedText?: string;
    }>(),
    {
        state: 'closed',
        pending: false,
        static: false,
        toggle: false,
        kit: undefined,
        flipOnReveal: true,
        flipKey: 0,
        shakeKey: 0,
        rightText: 'Right',
        wrongText: 'Wrong',
        missedText: 'Missed',
    },
);

const emit = defineEmits<{ click: [event: MouseEvent] }>();

const REVEALED: TileState[] = ['open', 'right', 'wrong', 'missed'];

const root = ref<HTMLElement | null>(null);
const flipping = ref(false);
const shaking = ref(false);

/** Ends a running CSS animation and starts it again in the next render. */
async function restart(flag: typeof flipping): Promise<void> {
    if (flag.value) {
        flag.value = false;
        await nextTick();
        void root.value?.offsetWidth;
    }
    flag.value = true;
}

watch(
    () => props.state,
    (now, before) => {
        if (now === 'wrong' && before !== 'wrong') void restart(shaking);
        else if (props.flipOnReveal && REVEALED.includes(now) && !REVEALED.includes(before)) void restart(flipping);
    },
);
watch(
    () => props.flipKey,
    () => void restart(flipping),
);
watch(
    () => props.shakeKey,
    () => void restart(shaking),
);

function onAnimationEnd(event: AnimationEvent): void {
    const el = event.target as HTMLElement;
    if (el === root.value && event.animationName === 'fx-shake') shaking.value = false;
    if (el.classList.contains('kit-tile-front')) flipping.value = false;
}

function onClick(event: MouseEvent): void {
    if (props.static || props.state === 'disabled') return;
    emit('click', event);
}

const word = computed(() => {
    switch (props.state) {
        case 'right':
            return props.rightText;
        case 'wrong':
            return props.wrongText;
        case 'missed':
            return props.missedText;
        default:
            return undefined;
    }
});

const isStatic = computed(() => props.static);
const style = computed(() => (props.kit ? { '--kit': TONE_VAR[props.kit] } : undefined));
const pressed = computed(() => {
    if (props.static) return undefined;
    if (props.state === 'selected') return 'true';
    return props.toggle ? 'false' : undefined;
});
</script>

<template>
    <component
        :is="isStatic ? 'div' : 'button'"
        ref="root"
        class="kit-tile"
        :class="{ 'kit-tile--static': isStatic, 'kit-tile--pending': pending, 'fx-shake': shaking }"
        :type="isStatic ? undefined : 'button'"
        :disabled="isStatic ? undefined : state === 'disabled'"
        :data-state="state"
        :aria-pressed="pressed"
        :aria-busy="pending ? 'true' : undefined"
        :style="style"
        @click="onClick"
        @animationend="onAnimationEnd"
        @animationcancel="onAnimationEnd"
    >
        <span class="kit-tile-face">
            <span class="kit-tile-card kit-tile-front" :class="{ 'kit-tile-front--flip': flipping }">
                <Icon v-if="state === 'right'" class="kit-tile-icon" name="Check" :size="20" :stroke-width="3" />
                <Icon v-else-if="state === 'wrong'" class="kit-tile-icon" name="X" :size="20" :stroke-width="3" />
                <span class="kit-tile-label"><slot /></span>
                <span v-if="word" class="sr-only">{{ word }}</span>
            </span>
            <span v-if="flipping" class="kit-tile-card kit-tile-back" aria-hidden="true"></span>
            <span v-if="pending" class="kit-tile-pulse" aria-hidden="true"></span>
        </span>
    </component>
</template>

<style scoped>
@layer kit {
    .kit-tile {
        /* Surface, edge, lip and ink per state; the kit tints the closed and open tiles. */
        --tile-kit: var(--kit, var(--c-floodlight));
        --tile-face: var(--c-night-2);
        --tile-edge: color-mix(in srgb, var(--tile-kit) 45%, var(--c-line));
        --tile-lip: color-mix(in srgb, var(--tile-kit) 30%, var(--c-night));
        --tile-ink: var(--c-chalk);
        --tile-fs: var(--fs-20);

        position: relative;
        display: inline-flex;
        flex-direction: column;
        min-width: 48px;
        min-height: 52px;
        margin: 0;
        padding: 0 0 4px;
        border: 0;
        border-radius: var(--r-tile);
        background: transparent;
        color: var(--tile-ink);
        font-family: var(--font-display);
        font-size: var(--tile-fs);
        font-style: italic;
        font-weight: 800;
        line-height: 1.05;
        letter-spacing: 0.01em;
        text-transform: uppercase;
        cursor: pointer;
        user-select: none;
        -webkit-tap-highlight-color: transparent;
        touch-action: manipulation;
    }

    .kit-tile::before {
        content: '';
        position: absolute;
        right: 0;
        bottom: 0;
        left: 0;
        height: calc(var(--r-tile) + 4px);
        border-radius: 0 0 var(--r-tile) var(--r-tile);
        background: var(--tile-lip);
        transform-origin: 50% 100%;
        transition: transform var(--dur-instant) var(--ease-out);
    }

    .kit-tile-face {
        position: relative;
        display: grid;
        flex: 1;
        transition: transform var(--dur-instant) var(--ease-out);
    }

    .kit-tile-card {
        display: flex;
        grid-area: 1 / 1;
        align-items: center;
        justify-content: center;
        gap: 6px;
        padding: 8px 10px;
        border: 2px solid var(--tile-edge);
        border-radius: var(--r-tile);
        background: var(--tile-face);
        text-align: center;
        backface-visibility: hidden;
    }

    .kit-tile-label {
        overflow-wrap: anywhere;
    }

    .kit-tile-icon {
        flex: none;
    }

    /* Pressed by a finger or the mouse, selected, or waiting for the server: the face sits on a 1 px lip. */
    .kit-tile:not(:disabled):not(.kit-tile--static):active .kit-tile-face,
    .kit-tile[data-state='selected'] .kit-tile-face,
    .kit-tile--pending .kit-tile-face {
        transform: translateY(3px);
    }

    .kit-tile:not(:disabled):not(.kit-tile--static):active::before,
    .kit-tile[data-state='selected']::before,
    .kit-tile--pending::before {
        transform: scaleY(0.8333); /* (14 + 1) / (14 + 4), as BaseButton */
    }

    .kit-tile[data-state='open'] {
        --tile-face: var(--c-chalk);
        --tile-edge: var(--c-chalk);
        --tile-lip: color-mix(in srgb, var(--tile-kit) 70%, #000);
        --tile-ink: var(--c-night);
    }

    .kit-tile[data-state='selected'] {
        --tile-face: color-mix(in srgb, var(--tile-kit) 22%, var(--c-night-2));
        --tile-edge: var(--c-floodlight);
    }

    .kit-tile[data-state='right'] {
        --tile-face: var(--c-turf);
        --tile-edge: var(--c-turf);
        --tile-lip: color-mix(in srgb, var(--c-turf) 50%, #000);
        --tile-ink: var(--c-night);
    }

    .kit-tile[data-state='wrong'] {
        --tile-face: var(--c-red);
        --tile-edge: var(--c-red);
        --tile-lip: color-mix(in srgb, var(--c-red) 50%, #000);
        --tile-ink: var(--c-night);
    }

    .kit-tile[data-state='missed'] {
        --tile-face: var(--c-night);
        --tile-edge: var(--c-mute);
        --tile-lip: var(--c-line);
        --tile-ink: var(--c-chalk);
    }

    .kit-tile[data-state='missed'] .kit-tile-front {
        border-style: dashed;
    }

    .kit-tile:disabled {
        cursor: not-allowed;
        opacity: 0.45;
    }

    .kit-tile--static {
        cursor: default;
    }

    .kit-tile--pending {
        cursor: progress;
    }

    /* The flip: the revealed face turns in from behind while the closed back turns away. */
    .kit-tile-back {
        --tile-face: var(--c-night-2);
        --tile-edge: color-mix(in srgb, var(--tile-kit) 45%, var(--c-line));
        transform: perspective(500px) rotateY(-180deg);
    }

    .kit-tile-front--flip {
        animation: kit-tile-flip-front var(--dur-reveal) var(--ease-out) both;
    }

    .kit-tile-back {
        animation: kit-tile-flip-back var(--dur-reveal) var(--ease-out) both;
    }

    @keyframes kit-tile-flip-front {
        from {
            transform: perspective(500px) rotateY(180deg);
        }
        to {
            transform: perspective(500px) rotateY(0deg);
        }
    }

    @keyframes kit-tile-flip-back {
        from {
            transform: perspective(500px) rotateY(0deg);
        }
        to {
            transform: perspective(500px) rotateY(-180deg);
        }
    }

    /* Checking: a veil over the face that breathes until the answer is in. */
    .kit-tile-pulse {
        grid-area: 1 / 1;
        border-radius: var(--r-tile);
        background: var(--c-chalk);
        opacity: 0.14;
        animation: kit-tile-pulse 0.9s ease-in-out infinite;
    }

    @keyframes kit-tile-pulse {
        0%,
        100% {
            opacity: 0.06;
        }
        50% {
            opacity: 0.26;
        }
    }

    @media (prefers-reduced-motion: reduce) {
        .kit-tile-front--flip {
            animation: fx-fade var(--dur-fade) linear both;
        }

        .kit-tile-back {
            display: none;
        }

        .kit-tile-pulse {
            animation: none;
        }
    }
}
</style>
