<script setup lang="ts">
import { computed, onMounted } from 'vue';
import GameTabs from '../components/GameTabs.vue';
import Associations from '../components/games/Associations.vue';
import Connections from '../components/games/Connections.vue';
import FullTime from '../components/games/FullTime.vue';
import LongestWord from '../components/games/LongestWord.vue';
import Quickfire from '../components/games/Quickfire.vue';
import StepByStep from '../components/games/StepByStep.vue';
import ScoreBar from '../components/ScoreBar.vue';
import TitleBand from '../components/TitleBand.vue';
import { useConfirm } from '../stores/confirm';
import { GAMES, useGame } from '../stores/game';

const store = useGame();
const confirm = useConfirm();
const current = computed(() => GAMES[store.tab] ?? GAMES[0]);
const unplayed = computed(() => (store.game ? Object.values(store.game.rounds).some((r) => !r.completed) : false));

onMounted(() => {
    if (!store.game) void store.loadCurrent();
});

/** Full Time finishes the game; with rounds still open the player confirms first. */
async function select(index: number): Promise<void> {
    if (GAMES[index]?.key === 'end' && store.game && !store.finished) {
        if (unplayed.value && !(await confirm.ask('Finish the game now? Anything you haven’t played scores nothing.', 'Finish game'))) {
            return;
        }
        await store.finish();
    }
    store.go(index);
}
</script>

<template>
    <TitleBand new-game />
    <ScoreBar />
    <GameTabs @select="select" />
    <p class="note">Sample questions for now; the Associations puzzle is yours.</p>
    <main>
        <p v-if="store.loading && !store.game" class="loading" data-testid="loading">Loading your game…</p>
        <div v-else-if="store.error" class="status end">
            <div class="who">Something went wrong</div>
            <div class="btns"><button class="primary" @click="store.loadCurrent()">Try again</button></div>
            <p>{{ store.error }}</p>
        </div>
        <template v-else-if="store.game">
            <p v-if="store.finished && current.key !== 'end'" class="banner">
                This game is finished. Use New game to play again.
            </p>
            <div v-if="current.key !== 'end'" class="ghead">
                <h2>{{ current.title }}</h2>
                <p>{{ current.description }}</p>
            </div>
            <LongestWord v-if="current.key === 'longest_word'" :key="`lw-${store.game.id}`" :round="store.game.rounds.longest_word" @next="select" />
            <Connections v-else-if="current.key === 'connections'" :key="`cn-${store.game.id}`" :round="store.game.rounds.connections" @next="select" />
            <Quickfire v-else-if="current.key === 'quickfire'" :key="`qf-${store.game.id}`" :round="store.game.rounds.quickfire" @next="select" />
            <StepByStep v-else-if="current.key === 'steps'" :key="`st-${store.game.id}`" :round="store.game.rounds.steps" @next="select" />
            <Associations v-else-if="current.key === 'associations'" :key="`as-${store.game.id}`" :round="store.game.rounds.associations" @next="select" />
            <FullTime v-else :game="store.game" />
        </template>
    </main>
</template>
