<script setup lang="ts">
import { computed } from 'vue';
import { useAuth } from '../stores/auth';
import { GAMES, useGame } from '../stores/game';

const auth = useAuth();
const store = useGame();

const sub = computed(() => {
    const g = GAMES[store.tab];
    const game = store.game;
    if (!g || !game) return '';
    if (g.key === 'end') return 'Full time';
    const round = game.rounds[g.key];
    return `${g.title}: ${round.score} of ${round.max}`;
});
</script>

<template>
    <div class="top">
        <div class="bar">
            <div class="who-name" data-testid="player-name">{{ auth.user?.name }}</div>
            <div class="score" data-testid="score">{{ store.game?.total ?? 0 }}<span>/ {{ store.game?.max ?? 194 }}</span></div>
            <small>{{ sub }}</small>
        </div>
    </div>
</template>
