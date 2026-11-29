<script setup lang="ts">
import { ref } from 'vue';
import { prefersReduced } from '../fx/motion';

// Points chips flying into the score bug: "+10" in Turf, "-5" in Red card (the sign always shows), from the tapped
// element's box to the score's box, by transform and opacity only (Web Animations). Each chip removes itself when
// its flight ends; several may be in the air at once. Under reduced motion a chip fades in and out right under the
// target, centred on it (--dur-fade, 120 ms), instead of flying: never over the score, so the total stays readable. The layer is teleported to body, decorative (aria-hidden) and never takes
// input. A delta of 0 does not fly. The score itself changes in the store at once: the flight is only on top.
//
// Use: <PointsFly ref="points" />, then points.value?.fly({ from, to, delta }).

interface Flight {
    id: number;
    /** The chip's start (the centre of `from`; under reduced motion the middle of the bottom of `to`), in viewport px. */
    x: number;
    y: number;
    /** From the start to the centre of `to`. */
    dx: number;
    dy: number;
    delta: number;
    reduced: boolean;
}

const FLIGHT_MS = 720;
const FADE_MS = 120;
const HOLD_MS = 360;
/** Under reduced motion: the gap between the score's bottom and the chip. */
const BELOW_PX = 6;

const flights = ref<Flight[]>([]);
const started = new WeakSet<Element>();
let next = 0;

function centre(r: DOMRect): [number, number] {
    return [r.left + r.width / 2, r.top + r.height / 2];
}

/** Flies `delta` from the box `from` to the box `to` (viewport coordinates, getBoundingClientRect). */
function fly({ from, to, delta }: { from: DOMRect; to: DOMRect; delta: number }): void {
    if (delta === 0) return;
    const [fx, fy] = centre(from);
    const [tx, ty] = centre(to);
    const reduced = prefersReduced.value;
    flights.value.push({
        id: ++next,
        x: reduced ? tx : fx,
        y: reduced ? to.bottom + BELOW_PX : fy,
        dx: reduced ? 0 : tx - fx,
        dy: reduced ? 0 : ty - fy,
        delta,
        reduced,
    });
}

function remove(id: number): void {
    flights.value = flights.value.filter((f) => f.id !== id);
}

/** Starts a chip's animation once, when its element mounts. */
function launch(el: unknown, f: Flight): void {
    if (!(el instanceof HTMLElement) || started.has(el)) return;
    started.add(el);
    let animation: Animation;
    if (f.reduced) {
        const total = FADE_MS * 2 + HOLD_MS;
        animation = el.animate(
            [
                { opacity: 0 },
                { opacity: 1, offset: FADE_MS / total },
                { opacity: 1, offset: (FADE_MS + HOLD_MS) / total },
                { opacity: 0 },
            ],
            { duration: total, easing: 'linear', fill: 'both' },
        );
    } else {
        const at = (x: number, y: number, s: number) => `translate(${x}px, ${y}px) scale(${s})`;
        animation = el.animate(
            [
                { transform: at(0, 0, 0.6), opacity: 0 },
                { transform: at(0, -18, 1.15), opacity: 1, offset: 0.18, easing: 'cubic-bezier(0.2, 0.8, 0.2, 1)' },
                { transform: at(f.dx, f.dy, 0.9), opacity: 1, offset: 0.82 },
                { transform: at(f.dx, f.dy, 0.6), opacity: 0 },
            ],
            { duration: FLIGHT_MS, easing: 'linear', fill: 'both' },
        );
    }
    animation.finished.then(
        () => remove(f.id),
        () => remove(f.id),
    );
}

function label(delta: number): string {
    return delta > 0 ? `+${delta}` : String(delta);
}

defineExpose({ fly });
</script>

<template>
    <Teleport to="body">
        <div v-if="flights.length" class="kit-flylayer" data-testid="points-fly" aria-hidden="true">
            <span
                v-for="f in flights"
                :key="f.id"
                class="kit-fly-at"
                :class="{ 'kit-fly-at--below': f.reduced }"
                :style="{ left: `${f.x}px`, top: `${f.y}px` }"
                ><span
                    :ref="(el) => launch(el, f)"
                    class="kit-fly-chip t-number"
                    :data-sign="f.delta > 0 ? 'plus' : 'minus'"
                    >{{ label(f.delta) }}</span
                ></span
            >
        </div>
    </Teleport>
</template>

<style scoped>
@layer kit {
    .kit-flylayer {
        position: fixed;
        inset: 0;
        z-index: 60;
        overflow: hidden;
        pointer-events: none;
    }

    /* Puts the chip's centre on (left, top); the chip inside animates. */
    .kit-fly-at {
        position: absolute;
        transform: translate(-50%, -50%);
    }

    /* Under reduced motion (left, top) is the chip's top centre. */
    .kit-fly-at--below {
        transform: translateX(-50%);
    }

    .kit-fly-chip {
        display: block;
        padding: 6px 12px;
        border-radius: var(--r-chip);
        background: var(--c-turf);
        box-shadow: 0 4px 0 color-mix(in srgb, var(--c-turf) 50%, #000);
        color: var(--c-night);
        font-size: var(--fs-28);
        white-space: nowrap;
        opacity: 0;
        will-change: transform, opacity;
    }

    .kit-fly-chip[data-sign='minus'] {
        background: var(--c-red);
        box-shadow: 0 4px 0 color-mix(in srgb, var(--c-red) 50%, #000);
    }
}
</style>
