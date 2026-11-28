<script lang="ts">
import type { Component } from 'vue';

/** One round on the rail (Full Time included). */
export interface RailRound {
    /** The round's key, emitted with `select`. */
    key: string;
    /** The game title: the tab's whole accessible name. */
    title: string;
    /** The CSS custom property of the round's kit colour, e.g. "--kit-quickfire". Full Time has none (Floodlight). */
    kit?: string;
    /** The game's glyph (components/games/<folder>/Glyph.vue); Full Time has none and shows a trophy. */
    glyph?: Component;
    done: boolean;
    score: number;
    max: number;
}
</script>

<script setup lang="ts">
import { useId, useTemplateRef } from 'vue';
import Icon from '../ui/Icon.vue';

// The round rail: one tablist, a tab per round in play order. Each tab is a real button whose accessible name is
// exactly the game title; the glyph and the pip are decorative. A done round's pip fills in its kit colour and shows
// the score, which assistive tech reads as the tab's description ("18 points"). Keyboard: the arrow keys (Left and
// Right, Up and Down), Home and End move the focus with a roving tabindex; Enter, Space or a tap selects (manual
// activation: selecting Full Time asks to finish an open game, so focus alone must not select). `layout` 'rail' is
// the phone HUD (pips in one row, titles for assistive tech only), 'list' the desktop round list (1024 px and up).

const props = withDefaults(
    defineProps<{
        rounds: RailRound[];
        /** The selected round's key. */
        current: string | null;
        layout?: 'rail' | 'list';
        /** The id of the panel the tabs control (the stage). */
        panelId: string;
    }>(),
    { layout: 'rail' },
);

const emit = defineEmits<{ select: [key: string] }>();

const uid = useId();
const list = useTemplateRef<HTMLElement>('list');

function tabIndex(key: string, index: number): 0 | -1 {
    const selected = props.rounds.some((r) => r.key === props.current);
    return (selected ? key === props.current : index === 0) ? 0 : -1;
}

function focusTab(index: number): void {
    const tabs = list.value?.querySelectorAll<HTMLButtonElement>('[role="tab"]');
    if (!tabs?.length) return;
    tabs[(index + tabs.length) % tabs.length].focus();
}

function onKeydown(event: KeyboardEvent, index: number): void {
    const moves: Record<string, number> = {
        ArrowRight: index + 1,
        ArrowDown: index + 1,
        ArrowLeft: index - 1,
        ArrowUp: index - 1,
        Home: 0,
        End: props.rounds.length - 1,
    };
    const to = moves[event.key];
    if (to === undefined) return;
    event.preventDefault();
    focusTab(to);
}

</script>

<template>
    <div
        ref="list"
        class="kit-rail"
        :class="`kit-rail--${layout}`"
        role="tablist"
        aria-label="Rounds"
        :aria-orientation="layout === 'list' ? 'vertical' : 'horizontal'"
    >
        <button
            v-for="(r, i) in rounds"
            :id="`${uid}-tab-${r.key}`"
            :key="r.key"
            type="button"
            role="tab"
            class="kit-rail-tab"
            :aria-selected="r.key === current ? 'true' : 'false'"
            :aria-controls="panelId"
            :aria-describedby="r.done ? `${uid}-desc-${r.key}` : undefined"
            :tabindex="tabIndex(r.key, i)"
            :data-done="r.done ? 'true' : 'false'"
            :data-current="r.key === current ? 'true' : 'false'"
            :style="{ '--rail-kit': `var(${r.kit ?? '--c-floodlight'})` }"
            @click="emit('select', r.key)"
            @keydown="onKeydown($event, i)"
        >
            <span class="kit-rail-glyph" aria-hidden="true">
                <component :is="r.glyph" v-if="r.glyph" :size="layout === 'list' ? 24 : 20" />
                <Icon v-else name="Trophy" :size="layout === 'list' ? 24 : 20" />
            </span>
            <span class="kit-rail-title t-display" :class="{ 'sr-only': layout === 'rail' }" data-testid="round-name">{{ r.title }}</span>
            <span class="kit-rail-pip-slot" aria-hidden="true"
                ><span class="kit-rail-pip" data-testid="pip" aria-hidden="true"
                    ><span v-if="r.done" class="kit-rail-score t-number" data-testid="pip-score" aria-hidden="true">{{
                        r.score
                    }}</span></span
                ></span
            >
            <span v-if="layout === 'list'" class="kit-rail-max t-number" aria-hidden="true">/ {{ r.max }}</span>
            <span v-if="r.done" :id="`${uid}-desc-${r.key}`" class="sr-only" aria-hidden="true"
                >{{ r.score }} points</span
            >
        </button>
    </div>
</template>

<style scoped>
@layer kit {
    .kit-rail {
        display: flex;
        gap: 4px;
    }

    .kit-rail--list {
        flex-direction: column;
        gap: 6px;
    }

    .kit-rail-tab {
        position: relative;
        display: flex;
        align-items: center;
        justify-content: center;
        min-width: 44px;
        min-height: 48px;
        margin: 0;
        border: 1px solid transparent;
        border-radius: var(--r-chip);
        background: transparent;
        color: var(--c-mute);
        cursor: pointer;
        -webkit-tap-highlight-color: transparent;
    }

    .kit-rail--rail .kit-rail-tab {
        flex: 1 1 0;
        flex-direction: column;
        gap: 4px;
        padding: 4px 2px 6px;
    }

    /* The gaps and the name's size leave room for the longest name next to a three-digit pip and "/ 194" in the
       264 px round list column. */
    .kit-rail--list .kit-rail-tab {
        justify-content: flex-start;
        gap: 8px;
        padding: 8px 12px;
        border-color: var(--c-line);
        background: var(--c-night-2);
        text-align: left;
    }

    .kit-rail-tab[aria-selected='true'] {
        border-color: var(--c-floodlight);
        background: color-mix(in srgb, var(--rail-kit) 14%, var(--c-night-2));
        color: var(--c-chalk);
    }

    .kit-rail-glyph {
        display: inline-flex;
        color: var(--rail-kit);
    }

    .kit-rail-title {
        flex: 1 1 auto;
        overflow: hidden;
        font-size: var(--fs-16);
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    /* The pip's slot is as tall as a done pip from the start, so the tab (and the HUD) keeps its height when a round
       ends and the pip fills in. */
    .kit-rail-pip-slot {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex: none;
        min-width: 26px;
        height: 22px;
    }

    .kit-rail--list .kit-rail-pip-slot {
        min-width: 36px;
        height: 28px;
    }

    /* The pip: a ring in the kit colour; filled, with the score, once the round is done. */
    .kit-rail-pip {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex: none;
        min-width: 14px;
        height: 14px;
        border: 2px solid var(--rail-kit);
        border-radius: 999px;
    }

    .kit-rail-tab[data-done='true'] .kit-rail-pip {
        min-width: 26px;
        height: 22px;
        padding: 0 5px;
        background: var(--rail-kit);
        color: var(--c-night);
    }

    .kit-rail--list .kit-rail-tab[data-done='true'] .kit-rail-pip {
        min-width: 36px;
        height: 28px;
    }

    .kit-rail-score {
        font-size: var(--fs-14);
        line-height: 1;
    }

    .kit-rail--list .kit-rail-score {
        font-size: var(--fs-20);
    }

    .kit-rail-max {
        flex: none;
        color: var(--c-mute);
        font-size: var(--fs-14);
    }
}
</style>
