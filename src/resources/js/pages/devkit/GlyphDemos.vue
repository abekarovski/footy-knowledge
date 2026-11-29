<script setup lang="ts">
// /dev/kit section for fx/ and the game glyphs: every glyph in its kit colour at 20 and 48 px, a panel swapped
// through withViewTransition, a small router wrapped by installRouterViewTransitions, and the reduced-motion state.
import { onBeforeUnmount, onMounted, ref, type Component } from 'vue';
import { createMemoryHistory, createRouter } from 'vue-router';
import AssociationsGlyph from '../../components/games/associations/Glyph.vue';
import ConnectionsGlyph from '../../components/games/connections/Glyph.vue';
import LongestWordGlyph from '../../components/games/longest-word/Glyph.vue';
import QuickfireGlyph from '../../components/games/quickfire/Glyph.vue';
import StepByStepGlyph from '../../components/games/step-by-step/Glyph.vue';
import { domAnimation, flightOrFade, LazyMotion, m, MotionConfig, prefersReduced, presets } from '../../fx/motion';
import { installRouterViewTransitions, withViewTransition } from '../../fx/viewTransition';

const glyphs: { folder: string; title: string; kit: string; glyph: Component }[] = [
    { folder: 'longest-word', title: 'Longest Word', kit: '--kit-longest-word', glyph: LongestWordGlyph },
    { folder: 'connections', title: 'Connections', kit: '--kit-connections', glyph: ConnectionsGlyph },
    { folder: 'quickfire', title: 'Quickfire', kit: '--kit-quickfire', glyph: QuickfireGlyph },
    { folder: 'step-by-step', title: 'Step by Step', kit: '--kit-steps', glyph: StepByStepGlyph },
    { folder: 'associations', title: 'Associations', kit: '--kit-associations', glyph: AssociationsGlyph },
];

// withViewTransition: the panel flips between two states; "done" shows once the DOM has the new state.
const fullTime = ref(false);
const transitionState = ref<'idle' | 'updating' | 'done'>('idle');

async function swapPanel(): Promise<void> {
    transitionState.value = 'updating';
    await withViewTransition(() => {
        fullTime.value = !fullTime.value;
    });
    transitionState.value = 'done';
}

// installRouterViewTransitions on a router of its own (memory history, two routes, an async guard like the app's
// auth check), so the helper runs here without touching the app's router.
const Blank: Component = { render: () => null };
const demoRouter = createRouter({
    history: createMemoryHistory(),
    routes: [
        { path: '/home', component: Blank },
        { path: '/table', component: Blank },
    ],
});
const guardRuns = ref(0);
demoRouter.beforeEach(async () => {
    await new Promise((resolve) => setTimeout(resolve, 30));
    guardRuns.value++;
    return true;
});
const uninstall = installRouterViewTransitions(demoRouter);
const route = demoRouter.currentRoute;

function switchRoute(): void {
    void demoRouter.push(route.value.path === '/home' ? '/table' : '/home');
}

onMounted(() => void demoRouter.push('/home'));
onBeforeUnmount(uninstall);
</script>

<template>
    <section class="fxd" data-testid="devkit-fx" aria-labelledby="devkit-fx-title">
        <h2 id="devkit-fx-title" class="t-display fxd-title">Motion and game glyphs</h2>

        <ul class="fxd-glyphs">
            <li
                v-for="g in glyphs"
                :key="g.folder"
                class="fxd-glyph"
                :style="{ color: `var(${g.kit})` }"
                :data-testid="`glyph-${g.folder}`"
            >
                <component :is="g.glyph" :size="20" />
                <component :is="g.glyph" :size="48" />
                <span class="fxd-name">{{ g.title }}</span>
            </li>
        </ul>

        <div class="fxd-row">
            <p class="fxd-readout">
                Reduced motion: <b data-testid="fx-reduced">{{ prefersReduced ? 'on' : 'off' }}</b>
            </p>
        </div>

        <div class="fxd-row">
            <MotionConfig reduced-motion="user">
                <LazyMotion :features="domAnimation">
                    <div class="fxd-panel" :class="{ 'is-full-time': fullTime }" aria-live="polite">
                        <m.span
                            :key="fullTime ? 'ft' : 'ko'"
                            class="t-display fxd-panel-text"
                            data-testid="fx-panel"
                            :initial="{ opacity: 0, y: 8 }"
                            :animate="{ opacity: 1, y: 0 }"
                            :transition="flightOrFade(presets.move)"
                            >{{ fullTime ? 'Full time' : 'Kick-off' }}</m.span
                        >
                    </div>
                </LazyMotion>
            </MotionConfig>
            <button type="button" class="fxd-button" data-testid="fx-view-transition" @click="swapPanel">
                Swap with a view transition
            </button>
            <p class="fxd-readout">
                Update: <b data-testid="fx-transition-state">{{ transitionState }}</b>
            </p>
        </div>

        <div class="fxd-row">
            <p class="fxd-readout fxd-route">
                Route: <b data-testid="fx-route">{{ route.path }}</b>
            </p>
            <button type="button" class="fxd-button" data-testid="fx-route-transition" @click="switchRoute">
                Change route
            </button>
            <p class="fxd-readout">
                Guard runs: <b data-testid="fx-route-guards">{{ guardRuns }}</b>
            </p>
        </div>
    </section>
</template>

<style scoped>
@layer kit {
    .fxd {
        display: grid;
        gap: 16px;
        padding: 16px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
        color: var(--c-chalk);
    }

    .fxd-title {
        margin: 0;
        font-size: var(--fs-28);
    }

    .fxd-glyphs {
        display: flex;
        flex-wrap: wrap;
        gap: 12px;
        margin: 0;
        padding: 0;
        list-style: none;
    }

    .fxd-glyph {
        display: grid;
        grid-template-columns: auto auto;
        align-items: center;
        justify-items: center;
        gap: 8px 12px;
        min-width: 120px;
        padding: 12px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-tile);
    }

    .fxd-name {
        grid-column: 1 / -1;
        color: var(--c-chalk);
        font-size: var(--fs-14);
    }

    .fxd-row {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 12px;
    }

    .fxd-readout {
        margin: 0;
        color: var(--c-mute);
        font-size: var(--fs-14);
    }

    .fxd-readout b {
        color: var(--c-chalk);
    }

    .fxd-route b {
        view-transition-name: fx-route;
    }

    .fxd-panel {
        display: grid;
        place-items: center;
        min-width: 160px;
        min-height: 64px;
        padding: 8px 16px;
        border-radius: var(--r-tile);
        background: var(--c-night);
        view-transition-name: fx-panel;
    }

    .fxd-panel.is-full-time {
        background: var(--c-line);
    }

    .fxd-panel-text {
        display: inline-block;
        font-size: var(--fs-20);
    }

    .fxd-button {
        min-height: 48px;
        padding: 0 16px;
        border: 0;
        border-radius: var(--r-tile);
        background: var(--c-floodlight);
        color: var(--c-night);
        font: 800 italic var(--fs-16) var(--font-display);
        text-transform: uppercase;
        cursor: pointer;
    }
}
</style>
