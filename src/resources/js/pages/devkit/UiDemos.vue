<script setup lang="ts">
import { ref } from 'vue';
import { push } from '../../composables/toasts';
import BaseButton from '../../ui/BaseButton.vue';
import Chip from '../../ui/Chip.vue';
import Icon, { ICONS, type IconName } from '../../ui/Icon.vue';
import NumberRoll from '../../ui/NumberRoll.vue';
import ProgressRing from '../../ui/ProgressRing.vue';
import Sheet from '../../ui/Sheet.vue';
import Skeleton from '../../ui/Skeleton.vue';
import Toast from '../../ui/Toast.vue';

// Every ui/ part in every state, for /dev/kit (e2e/devkit-ui.spec.ts and the visual baselines). Each state sits in an
// element with data-testid="ui-<part>-<state>".

const sheetOpen = ref(false);
const score = ref(0);
const toggled = ref(true);
const iconNames = Object.keys(ICONS) as IconName[];
</script>

<template>
    <section class="ui-demos" data-testid="devkit-ui">
        <h2 class="ui-demos-title t-display">UI parts</h2>

        <h3 class="ui-demos-sub t-display">BaseButton</h3>
        <div class="ui-demos-row">
            <BaseButton data-testid="ui-button-primary">Kick off</BaseButton>
            <BaseButton data-testid="ui-button-secondary" variant="secondary">My games</BaseButton>
            <BaseButton data-testid="ui-button-ghost" variant="ghost">Cancel</BaseButton>
            <BaseButton data-testid="ui-button-danger" variant="danger">New game</BaseButton>
            <BaseButton data-testid="ui-button-pressed" variant="secondary" :pressed="toggled" @click="toggled = !toggled">
                Toggle
            </BaseButton>
            <BaseButton data-testid="ui-button-disabled" disabled>Submit</BaseButton>
            <BaseButton data-testid="ui-button-busy" busy>Checking</BaseButton>
            <BaseButton data-testid="ui-button-icon" variant="secondary" icon="RotateCcw">Play again</BaseButton>
            <BaseButton data-testid="ui-button-small" size="sm" icon="Info" aria-label="Rule" />
            <BaseButton data-testid="ui-button-large" size="lg">Full Time</BaseButton>
        </div>

        <h3 class="ui-demos-sub t-display">Sheet</h3>
        <div class="ui-demos-row">
            <BaseButton data-testid="ui-sheet-open" variant="secondary" @click="sheetOpen = true">Open sheet</BaseButton>
        </div>
        <Sheet :open="sheetOpen" title="Demo sheet" @close="sheetOpen = false">
            <p class="ui-demos-text">Start a new game? Your current game counts as finished.</p>
            <template #actions>
                <BaseButton data-autofocus @click="sheetOpen = false">New game</BaseButton>
                <BaseButton variant="ghost" @click="sheetOpen = false">Cancel</BaseButton>
            </template>
        </Sheet>

        <h3 class="ui-demos-sub t-display">Toast</h3>
        <div class="ui-demos-row">
            <BaseButton data-testid="ui-toast-info" variant="secondary" @click="push('An info toast.', 'info')">
                Info toast
            </BaseButton>
            <BaseButton data-testid="ui-toast-error" variant="secondary" @click="push('An error toast.', 'error')">
                Error toast
            </BaseButton>
            <BaseButton data-testid="ui-toast-success" variant="secondary" @click="push('A success toast.', 'success')">
                Success toast
            </BaseButton>
        </div>
        <Toast />

        <h3 class="ui-demos-sub t-display">Skeleton</h3>
        <div class="ui-demos-grid">
            <Skeleton data-testid="ui-skeleton-line" />
            <Skeleton data-testid="ui-skeleton-lines" :lines="3" />
            <Skeleton data-testid="ui-skeleton-block" shape="block" height="72px" />
            <Skeleton data-testid="ui-skeleton-circle" shape="circle" width="56px" />
        </div>

        <h3 class="ui-demos-sub t-display">Icon</h3>
        <div class="ui-demos-row" data-testid="ui-icon-all">
            <span v-for="name in iconNames" :key="name" class="ui-demos-icon" :title="name">
                <Icon :name="name" :size="24" />
            </span>
        </div>
        <div class="ui-demos-row" data-testid="ui-icon-labelled">
            <Icon name="Volume2" :size="28" label="Sound on" />
            <span class="ui-demos-text">With a label: role img and an accessible name.</span>
        </div>

        <h3 class="ui-demos-sub t-display">NumberRoll</h3>
        <div class="ui-demos-row">
            <NumberRoll data-testid="ui-number-roll" class="ui-demos-number" :value="score" />
            <BaseButton data-testid="ui-number-roll-add" variant="secondary" size="sm" @click="score += 10">+10</BaseButton>
            <BaseButton data-testid="ui-number-roll-subtract" variant="secondary" size="sm" @click="score -= 5">-5</BaseButton>
        </div>

        <h3 class="ui-demos-sub t-display">ProgressRing</h3>
        <div class="ui-demos-row">
            <ProgressRing data-testid="ui-ring-normal" :value="42" :max="60" label="Time left" :size="72">42</ProgressRing>
            <ProgressRing data-testid="ui-ring-urgent" :value="7" :max="60" urgent label="Time left" :size="72">7</ProgressRing>
            <ProgressRing data-testid="ui-ring-kit" :value="3" :max="10" tone="quickfire" :size="72">3</ProgressRing>
            <ProgressRing data-testid="ui-ring-empty" :value="0" :max="60" tone="you" :size="72">0</ProgressRing>
        </div>

        <h3 class="ui-demos-sub t-display">Chip</h3>
        <div class="ui-demos-row">
            <Chip data-testid="ui-chip-neutral">Neutral</Chip>
            <Chip data-testid="ui-chip-you" variant="you">You 42</Chip>
            <Chip data-testid="ui-chip-right" variant="right">Modrić</Chip>
            <Chip data-testid="ui-chip-wrong" variant="wrong">Kroos</Chip>
            <Chip data-testid="ui-chip-kit" variant="tone" tone="connections">Connections</Chip>
            <Chip data-testid="ui-chip-tried" variant="wrong" struck>Pirlo</Chip>
        </div>
    </section>
</template>

<style scoped>
@layer kit {
    .ui-demos {
        display: grid;
        gap: 12px;
    }

    .ui-demos-title {
        margin: 0;
        font-size: var(--fs-28);
    }

    .ui-demos-sub {
        margin: 16px 0 0;
        font-size: var(--fs-20);
        color: var(--c-mute);
    }

    .ui-demos-row {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 12px;
    }

    .ui-demos-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
        align-items: start;
        gap: 16px;
    }

    .ui-demos-icon {
        display: grid;
        place-items: center;
        width: 44px;
        height: 44px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-chip);
        color: var(--c-chalk);
    }

    .ui-demos-text {
        margin: 0;
        color: var(--c-mute);
    }

    .ui-demos-number {
        min-width: 3ch;
        font-size: var(--fs-64);
        color: var(--c-you);
    }
}
</style>
