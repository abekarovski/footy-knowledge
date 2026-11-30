<script setup lang="ts">
import type { AppNotification } from '../types';

// The notifications as a list, newest first (the order of `items`): the text and the time of each. A notification is
// marked new (a floodlight dot and "Unread" for assistive tech) while it is unread or its id is in `highlight` (read
// by opening the list, still shown as new until it closes). The text is the server's, shown as plain text. Props in,
// nothing out.

defineProps<{
    items: AppNotification[];
    /** Ids shown as new although already read on the server. */
    highlight: string[];
}>();

const time = (iso: string): string =>
    new Date(iso).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
</script>

<template>
    <p v-if="items.length === 0" class="kit-notes-empty">No notifications yet.</p>
    <ol v-else class="kit-notes">
        <li
            v-for="n in items"
            :key="n.id"
            class="kit-note"
            data-testid="notification"
            :data-unread="n.read_at === null || highlight.includes(n.id) ? 'true' : 'false'"
        >
            <span v-if="n.read_at === null || highlight.includes(n.id)" class="kit-note-dot" aria-hidden="true"></span>
            <span v-if="n.read_at === null || highlight.includes(n.id)" class="sr-only">Unread</span>
            <p class="kit-note-text">{{ n.text }}</p>
            <time class="kit-note-time" :datetime="n.created_at">{{ time(n.created_at) }}</time>
        </li>
    </ol>
</template>

<style scoped>
@layer kit {
    .kit-notes,
    .kit-notes-empty {
        margin: 0;
    }

    .kit-notes {
        display: grid;
        gap: 8px;
        padding: 0;
        list-style: none;
    }

    .kit-notes-empty {
        color: var(--c-mute);
    }

    .kit-note {
        position: relative;
        display: grid;
        gap: 2px;
        padding: 10px 12px 10px 28px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-chip);
        background: var(--c-night);
    }

    .kit-note[data-unread='true'] {
        border-color: var(--c-floodlight);
    }

    .kit-note-dot {
        position: absolute;
        top: 16px;
        left: 11px;
        width: 8px;
        height: 8px;
        border-radius: 50%;
        background: var(--c-floodlight);
    }

    .kit-note-text {
        margin: 0;
        overflow-wrap: anywhere;
        font: 600 var(--fs-16) / 1.3 var(--font-text);
    }

    .kit-note-time {
        color: var(--c-mute);
        font: 400 var(--fs-14) / 1.2 var(--font-text);
    }
}
</style>
