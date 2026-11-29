<script lang="ts">
/** The colours a ring or chip can wear: a game's kit or one of the signal colours. */
export type Tone =
    | 'floodlight'
    | 'you'
    | 'turf'
    | 'red'
    | 'longest-word'
    | 'connections'
    | 'quickfire'
    | 'steps'
    | 'associations';

export const TONE_VAR: Record<Tone, string> = {
    floodlight: 'var(--c-floodlight)',
    you: 'var(--c-you)',
    turf: 'var(--c-turf)',
    red: 'var(--c-red)',
    'longest-word': 'var(--kit-longest-word)',
    connections: 'var(--kit-connections)',
    quickfire: 'var(--kit-quickfire)',
    steps: 'var(--kit-steps)',
    associations: 'var(--kit-associations)',
};
</script>

<script setup lang="ts">
import { computed, useId } from 'vue';

// A ring that fills clockwise from 12 o'clock to value / max. It moves by transform only: the ring is two half rings,
// each clipped to one half of the circle and rotated into view (the right half shows 0 to 180 degrees, the left half
// 180 to 360). Urgent swaps the colour to Red card and pulses (scale and opacity); under prefers-reduced-motion the
// pulse is off and the colour stays. With a label it is a progressbar, without one it is decorative.

const props = withDefaults(
    defineProps<{
        value: number;
        max: number;
        tone?: Tone;
        urgent?: boolean;
        /** Diameter in px. */
        size?: number;
        /** Ring width as a share of the diameter, in viewBox units (of 100). */
        thickness?: number;
        /** The progressbar's accessible name; without one the ring is aria-hidden. */
        label?: string;
    }>(),
    { tone: 'floodlight', urgent: false, size: 64, thickness: 12, label: undefined },
);

const id = useId();
const fraction = computed(() => (props.max > 0 ? Math.min(1, Math.max(0, props.value / props.max)) : 0));
const angle = computed(() => fraction.value * 360);
const right = computed(() => Math.min(angle.value, 180));
const left = computed(() => Math.max(angle.value - 180, 0));

const r = 50;
const inner = computed(() => r - props.thickness);
// Half rings: the left one covers 180 to 360 degrees, the right one 0 to 180, both before rotation.
const leftHalf = computed(() => `M50 0 A50 50 0 0 0 50 100 L50 ${100 - props.thickness} A${inner.value} ${inner.value} 0 0 1 50 ${props.thickness} Z`);
const rightHalf = computed(() => `M50 0 A50 50 0 0 1 50 100 L50 ${100 - props.thickness} A${inner.value} ${inner.value} 0 0 0 50 ${props.thickness} Z`);

const colour = computed(() => (props.urgent ? TONE_VAR.red : TONE_VAR[props.tone]));
</script>

<template>
    <div
        class="ui-ring"
        :data-urgent="urgent ? 'true' : 'false'"
        :style="{ width: `${size}px`, height: `${size}px`, '--ring-c': colour }"
        v-bind="
            label
                ? { role: 'progressbar', 'aria-label': label, 'aria-valuemin': 0, 'aria-valuemax': max, 'aria-valuenow': value }
                : { 'aria-hidden': 'true' }
        "
    >
        <svg class="ui-ring-svg" viewBox="0 0 100 100" aria-hidden="true" focusable="false">
            <defs>
                <clipPath :id="`${id}-r`"><rect x="50" y="0" width="50" height="100" /></clipPath>
                <clipPath :id="`${id}-l`"><rect x="0" y="0" width="50" height="100" /></clipPath>
            </defs>
            <circle class="ui-ring-track" cx="50" cy="50" :r="r - thickness / 2" :stroke-width="thickness" fill="none" />
            <g :clip-path="`url(#${id}-r)`">
                <path
                    class="ui-ring-half"
                    :d="leftHalf"
                    :style="{ transform: `rotate(${right}deg)`, opacity: right > 0 ? 1 : 0 }"
                />
            </g>
            <g :clip-path="`url(#${id}-l)`">
                <path
                    class="ui-ring-half"
                    :d="rightHalf"
                    :style="{ transform: `rotate(${left}deg)`, opacity: left > 0 ? 1 : 0 }"
                />
            </g>
        </svg>
        <div v-if="$slots.default" class="ui-ring-centre"><slot /></div>
    </div>
</template>

<style scoped>
@layer kit {
    .ui-ring {
        position: relative;
        display: inline-grid;
        flex: none;
        place-items: center;
        color: var(--ring-c);
    }

    .ui-ring-svg {
        position: absolute;
        inset: 0;
        width: 100%;
        height: 100%;
        overflow: visible;
    }

    .ui-ring-track {
        stroke: var(--c-line);
    }

    .ui-ring-half {
        fill: currentColor;
        transform-box: view-box;
        transform-origin: 50px 50px;
        transition:
            transform var(--dur-move) linear,
            opacity var(--dur-instant) linear;
    }

    .ui-ring-centre {
        position: relative;
        color: var(--c-chalk);
        font-family: var(--font-display);
        font-style: italic;
        font-weight: 900;
        font-variant-numeric: tabular-nums;
        line-height: 1;
    }

    .ui-ring[data-urgent='true'] {
        animation: ui-ring-pulse 1s var(--ease-out) infinite;
    }

    @keyframes ui-ring-pulse {
        0%,
        100% {
            opacity: 1;
            transform: scale(1);
        }
        30% {
            opacity: 0.8;
            transform: scale(1.08);
        }
    }

    @media (prefers-reduced-motion: reduce) {
        .ui-ring[data-urgent='true'] {
            animation: none;
        }

        .ui-ring-half {
            transition: opacity var(--dur-instant) linear;
        }
    }
}
</style>
