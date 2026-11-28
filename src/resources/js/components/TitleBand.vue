<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useAuth } from '../stores/auth';
import { useConfirm } from '../stores/confirm';
import { useGame } from '../stores/game';

const props = defineProps<{ newGame?: boolean }>();

const auth = useAuth();
const game = useGame();
const confirm = useConfirm();
const router = useRouter();
const menuOpen = ref(false);

function close(): void {
    menuOpen.value = false;
}

function onKey(e: KeyboardEvent): void {
    if (e.key === 'Escape') close();
}

// The menu closes on Escape wherever the focus is.
watch(menuOpen, (open) => {
    if (open) document.addEventListener('keydown', onKey);
    else document.removeEventListener('keydown', onKey);
});
onBeforeUnmount(() => document.removeEventListener('keydown', onKey));

async function startOver(): Promise<void> {
    if (await confirm.ask('Start a new game? Your score will be cleared and new letters drawn.', 'Start over')) {
        await game.start();
        if (router.currentRoute.value.name !== 'play') await router.push({ name: 'play' });
    }
}

async function logout(): Promise<void> {
    close();
    await auth.logout();
    game.clear();
    await router.push({ name: 'login' });
}
</script>

<template>
    <header class="title">
        <div>
            <h1>Footy Knowledge</h1>
            <div v-if="auth.user" class="tright">
                <button v-if="props.newGame" @click="startOver">New game</button>
                <div class="menu">
                    <button type="button" aria-label="Menu" :aria-expanded="menuOpen" @click="menuOpen = !menuOpen">Menu</button>
                    <div v-if="menuOpen" class="drop" @click="close">
                        <RouterLink to="/play">Play</RouterLink>
                        <RouterLink to="/leaderboard">Leaderboard</RouterLink>
                        <RouterLink to="/history">My games</RouterLink>
                        <button type="button" @click.stop="logout">Log out</button>
                    </div>
                </div>
            </div>
        </div>
    </header>
</template>
