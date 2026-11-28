<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';

// A number whose changed digits roll to the new value: up for a higher value, down for a lower one (minus points).
// Outside a roll the element holds the plain value as its only text (textContent === String(value)); during a roll
// assistive tech reads the new value from a hidden copy and the rolling digits are aria-hidden. Under
// prefers-reduced-motion it never rolls. The digits move by transform only.

const props = withDefaults(
    defineProps<{
        value: number;
        /** Roll length in ms. */
        duration?: number;
    }>(),
    { duration: 420 },
);

interface Column {
    from: string;
    to: string;
}

interface Roll {
    id: number;
    dir: 'up' | 'down';
    columns: Column[];
}

const roll = ref<Roll | null>(null);
let rolls = 0;
let timer: number | undefined;

function reducedMotion(): boolean {
    return window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

/** Pairs the digits of both values from the right; a missing digit is ''. */
function columns(from: string, to: string): Column[] {
    const n = Math.max(from.length, to.length);
    const a = from.padStart(n, ' ');
    const b = to.padStart(n, ' ');
    return [...b].map((ch, i) => ({ from: a[i].trim(), to: ch.trim() }));
}

watch(
    () => props.value,
    (value, old) => {
        window.clearTimeout(timer);
        if (old === undefined || value === old || reducedMotion()) {
            roll.value = null;
            return;
        }
        roll.value = { id: ++rolls, dir: value > old ? 'up' : 'down', columns: columns(String(old), String(value)) };
        timer = window.setTimeout(() => (roll.value = null), props.duration);
    },
);

onBeforeUnmount(() => window.clearTimeout(timer));

const animation = computed(() => ({ animationDuration: `${props.duration}ms` }));
</script>

<template>
    <span class="ui-roll" :data-roll="roll?.dir"><template v-if="roll"><span class="sr-only">{{ value }}</span><span :key="roll.id" class="ui-roll-cols" aria-hidden="true"><span v-for="(c, i) in roll.columns" :key="i" class="ui-roll-col"><span v-if="c.from === c.to" class="ui-roll-digit">{{ c.to }}</span><span v-else class="ui-roll-strip" :style="animation"><span class="ui-roll-digit">{{ roll.dir === 'up' ? c.from : c.to }}</span><span class="ui-roll-digit">{{ roll.dir === 'up' ? c.to : c.from }}</span></span></span></span></template><template v-else>{{ value }}</template></span>
</template>

<style scoped>
@layer kit {
    .ui-roll {
        display: inline-block;
        font-family: var(--font-display);
        font-style: italic;
        font-weight: 900;
        font-variant-numeric: tabular-nums;
        line-height: 1;
        white-space: nowrap;
    }

    .ui-roll-cols {
        display: inline-flex;
    }

    .ui-roll-col {
        display: inline-block;
        height: 1em;
        overflow-x: visible;
        overflow-y: clip;
    }

    .ui-roll-strip {
        display: flex;
        flex-direction: column;
        animation-fill-mode: both;
        animation-timing-function: var(--ease-out);
    }

    .ui-roll-digit {
        display: block;
        height: 1em;
    }

    /* Up: the old digit leaves upwards, the new one comes from below. Down: the reverse. */
    .ui-roll[data-roll='up'] .ui-roll-strip {
        animation-name: ui-roll-up;
    }

    .ui-roll[data-roll='down'] .ui-roll-strip {
        animation-name: ui-roll-down;
    }

    @keyframes ui-roll-up {
        from {
            transform: translateY(0);
        }
        to {
            transform: translateY(-50%);
        }
    }

    @keyframes ui-roll-down {
        from {
            transform: translateY(-50%);
        }
        to {
            transform: translateY(0);
        }
    }
}
</style>
