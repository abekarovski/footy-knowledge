<script setup lang="ts">
import { computed, useId } from 'vue';
import Icon from '../ui/Icon.vue';

// The notifications bell: a 48x48 button in the look of the match HUD's buttons with the unread count as a badge
// at its top right (none at 0, 1 to 9, "9+" above). The badge is absolutely positioned, so it never moves anything.
// `ring` counts the notifications that arrived live: each increment shakes the icon once (the global `.fx-shake`,
// transform only, off under reduced motion). The icon's wrapper is keyed by it, so a new ring restarts the animation,
// and it is 0 at mount, so a mount never shakes. The wrapper is the icon's size: neither the button nor the badge moves.
// Props in, events out: the list and the store are components/NotificationsBell.vue's.

const props = withDefaults(defineProps<{ unread: number; ring?: number }>(), { ring: 0 });
const emit = defineEmits<{ open: [] }>();

const hint = useId();
const count = computed(() => (props.unread > 9 ? '9+' : String(props.unread)));
</script>

<template>
    <button
        type="button"
        class="kit-bell"
        aria-label="Notifications"
        :aria-describedby="unread > 0 ? hint : undefined"
        @click="emit('open')"
    >
        <span :key="ring" class="kit-bell-icon" :class="{ 'fx-shake': ring > 0 }" data-testid="bell-ring" aria-hidden="true">
            <Icon name="Bell" :size="24" />
        </span>
        <span v-if="unread > 0" class="kit-bell-badge t-number" data-testid="bell-badge" aria-hidden="true">{{ count }}</span>
        <span v-if="unread > 0" :id="hint" class="sr-only">{{ unread }} unread</span>
    </button>
</template>

<style scoped>
@layer kit {
    .kit-bell {
        position: relative;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex: none;
        width: 48px;
        height: 48px;
        padding: 0;
        border: 1px solid var(--c-line);
        border-radius: var(--r-tile);
        background: var(--c-night-2);
        color: var(--c-chalk);
        cursor: pointer;
        -webkit-tap-highlight-color: transparent;
    }

    .kit-bell-icon {
        display: inline-flex;
    }

    .kit-bell-badge {
        position: absolute;
        top: -6px;
        right: -6px;
        min-width: 20px;
        height: 20px;
        padding: 0 5px;
        border-radius: var(--r-chip);
        background: var(--c-floodlight);
        color: var(--c-night);
        font-size: var(--fs-14);
        line-height: 20px;
        text-align: center;
        pointer-events: none;
    }
}
</style>
