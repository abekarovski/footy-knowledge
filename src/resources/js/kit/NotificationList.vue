<script setup lang="ts">
import type { AppNotification } from '../types';
import BaseButton from '../ui/BaseButton.vue';

// The notifications as a list, newest first (the order of `items`): the text and the time of each. A notification is
// marked new (a floodlight dot and "Unread" for assistive tech) while it is unread or its id is in `highlight` (read
// by opening the list, still shown as new until it closes). The text is the server's, shown as plain text.
// The body of a row with a `link` is a link (`open`). A row has a button for each of its `actions` that has a label in
// `labels`, keyed "<type>:<action>" (`act`), and a button that deletes it (`remove`). A row whose id is in `gone` offers
// no action and reads "No longer pending.". "Delete all" is above a list with rows (`removeAll`). Props in, events out.

const props = withDefaults(
    defineProps<{
        items: AppNotification[];
        /** Ids shown as new although already read on the server. */
        highlight: string[];
        /** The text of each action button. */
        labels?: Record<string, string>;
        /** Per notification id, the key of the action in flight: that button is busy, the row's other actions disabled. */
        busy?: Record<string, string>;
        /** Ids of the rows closed here: what they ask about is no longer open. */
        gone?: string[];
    }>(),
    { labels: () => ({}), busy: () => ({}), gone: () => [] },
);

const emit = defineEmits<{
    open: [n: AppNotification];
    act: [n: AppNotification, key: string];
    remove: [n: AppNotification];
    removeAll: [];
}>();

function actions(n: AppNotification): { key: string; label: string }[] {
    if (props.gone.includes(n.id)) return [];
    return n.actions.flatMap((key) => {
        const label = props.labels[`${n.type}:${key}`];
        return label ? [{ key, label }] : [];
    });
}

function onBody(event: MouseEvent, n: AppNotification): void {
    if (n.link === null) return;
    event.preventDefault();
    emit('open', n);
}

const time = (iso: string): string =>
    new Date(iso).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
</script>

<template>
    <p v-if="items.length === 0" class="kit-notes-empty">No notifications yet.</p>
    <div v-else class="kit-notes-box">
        <BaseButton class="kit-notes-clear" variant="secondary" size="sm" data-testid="notifications-delete-all" @click="emit('removeAll')">
            Delete all
        </BaseButton>
        <ol class="kit-notes">
            <li
                v-for="n in items"
                :key="n.id"
                class="kit-note"
                data-testid="notification"
                :data-unread="n.read_at === null || highlight.includes(n.id) ? 'true' : 'false'"
            >
                <span v-if="n.read_at === null || highlight.includes(n.id)" class="kit-note-dot" aria-hidden="true"></span>
                <span v-if="n.read_at === null || highlight.includes(n.id)" class="sr-only">Unread</span>
                <component
                    :is="n.link === null ? 'div' : 'a'"
                    class="kit-note-body"
                    :href="n.link ?? undefined"
                    :data-testid="n.link === null ? undefined : 'notification-open'"
                    @click="onBody($event, n)"
                >
                    <p class="kit-note-text">{{ n.text }}</p>
                    <time class="kit-note-time" :datetime="n.created_at">{{ time(n.created_at) }}</time>
                </component>
                <BaseButton variant="ghost" size="sm" icon="Trash2" aria-label="Delete notification" @click="emit('remove', n)" />
                <span v-if="gone.includes(n.id)" class="kit-note-gone" data-testid="notification-gone">No longer pending.</span>
                <div v-else-if="actions(n).length > 0" class="kit-note-actions">
                    <BaseButton
                        v-for="(a, i) in actions(n)"
                        :key="a.key"
                        :variant="i === 0 ? 'primary' : 'secondary'"
                        size="sm"
                        :busy="busy[n.id] === a.key"
                        :disabled="!!busy[n.id] && busy[n.id] !== a.key"
                        @click="emit('act', n, a.key)"
                    >
                        {{ a.label }}
                    </BaseButton>
                </div>
            </li>
        </ol>
    </div>
</template>

<style scoped>
@layer kit {
    .kit-notes,
    .kit-notes-empty {
        margin: 0;
    }

    .kit-notes-box,
    .kit-notes {
        display: grid;
        gap: 8px;
    }

    .kit-notes {
        padding: 0;
        list-style: none;
    }

    .kit-notes-clear {
        justify-self: end;
    }

    .kit-notes-empty {
        color: var(--c-mute);
    }

    /* The body and the delete button side by side, the actions or the note under them. */
    .kit-note {
        position: relative;
        display: grid;
        grid-template-columns: minmax(0, 1fr) auto;
        align-items: start;
        gap: 8px;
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

    .kit-note-body {
        display: grid;
        align-content: start;
        gap: 2px;
        min-width: 0;
        min-height: 48px;
        border-radius: var(--r-chip);
        color: inherit;
        text-decoration: none;
        -webkit-tap-highlight-color: transparent;
    }

    .kit-note-actions,
    .kit-note-gone {
        grid-column: 1 / -1;
    }

    .kit-note-actions {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
    }

    .kit-note-gone {
        color: var(--c-mute);
        font: 600 var(--fs-14) / 1.2 var(--font-text);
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
