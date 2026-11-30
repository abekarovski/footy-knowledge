<script setup lang="ts">
import { onBeforeUnmount, watch } from 'vue';
import { useRoute } from 'vue-router';
import BellButton from '../kit/BellButton.vue';
import NotificationList from '../kit/NotificationList.vue';
import { useNotifications } from '../stores/notifications';
import Sheet from '../ui/Sheet.vue';

// The bell with its list: the button shows the unread count, tapping it opens the list in a sheet and marks every
// notification read (stores/notifications.ts). In the app shell's top bar and in the match HUD (the class is the
// parent's, for its grid area).

const store = useNotifications();
const route = useRoute();

// The open state is the store's, shared by the two bells (app shell, match HUD). A route change closes the list:
// within a shell this bell stays mounted, from one shell to the other it is unmounted and the next one mounts.
watch(() => route.path, () => store.closeList());
onBeforeUnmount(() => store.closeList());
</script>

<template>
    <div class="bell">
        <BellButton :unread="store.unread" @open="store.openList()" />
        <Sheet :open="store.open" title="Notifications" @close="store.closeList()">
            <NotificationList :items="store.items" :highlight="store.highlight" />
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
