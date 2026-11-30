<script setup lang="ts">
import { computed, useId } from 'vue';
import Icon from '../ui/Icon.vue';

// The notifications bell: a 48x48 button in the look of the match HUD's buttons with the unread count as a badge
// at its top right (none at 0, 1 to 9, "9+" above). The badge is absolutely positioned, so it never moves anything.
// Props in, events out: the list and the store are components/NotificationsBell.vue's.

const props = defineProps<{ unread: number }>();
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
        <Icon name="Bell" :size="24" />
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
