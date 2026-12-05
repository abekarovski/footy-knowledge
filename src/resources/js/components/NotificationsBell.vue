<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import BellButton from '../kit/BellButton.vue';
import NotificationList from '../kit/NotificationList.vue';
import { labels } from '../notifications/actions';
import { useConfirm } from '../stores/confirm';
import { useNotifications } from '../stores/notifications';
import type { AppNotification } from '../types';
import Sheet from '../ui/Sheet.vue';

// The bell with its list: the button shows the unread count, tapping it opens the list in a sheet and marks every
// notification read (stores/notifications.ts). In the app shell's top bar and in the match HUD (the class is the
// parent's, for its grid area). Each notification that arrives live rings the bell (the store's onArrive): the icon
// shakes; the chime is the store's.
// A row offers what the server says: a tap on its body closes the list and opens its link, its action buttons run
// through the store, and a row is deleted on its own or with all the others, after the confirm.

const store = useNotifications();
const confirm = useConfirm();
const route = useRoute();
const router = useRouter();

// The open state is the store's, shared by the two bells (app shell, match HUD). A route change closes the list:
// within a shell this bell stays mounted, from one shell to the other it is unmounted and the next one mounts.
watch(() => route.path, () => store.closeList());

/** Opens a row's link, a path of this app. */
function open(n: AppNotification): void {
    if (!n.link?.startsWith('/')) return;
    store.closeList();
    void router.push(n.link);
}

async function removeAll(): Promise<void> {
    if (await confirm.ask('Delete all notifications?', 'Delete all')) await store.removeAll();
}

const ring = ref(0);
const stopArrive = store.onArrive(() => ring.value++);

onBeforeUnmount(() => {
    stopArrive();
    store.closeList();
});
</script>

<template>
    <div class="bell">
        <BellButton :unread="store.unread" :ring="ring" @open="store.openList()" />
        <Sheet :open="store.open" title="Notifications" @close="store.closeList()">
            <NotificationList
                :items="store.items"
                :highlight="store.highlight"
                :labels="labels"
                :busy="store.busy"
                :gone="store.gone"
                @open="open"
                @act="store.act"
                @remove="store.remove($event.id)"
                @remove-all="removeAll"
            />
        </Sheet>
    </div>
</template>

<style scoped>
@layer kit {
    .bell {
        display: inline-flex;
    }
}
</style>
