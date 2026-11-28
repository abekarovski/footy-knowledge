<script setup lang="ts">
import { computed } from 'vue';
import { useAuth } from '../../stores/auth';
import { GAMES, useGame } from '../../stores/game';
import type { Game, RoundKey } from '../../types';

const props = defineProps<{ game: Game }>();
const auth = useAuth();
const store = useGame();

const rows = computed(() =>
    GAMES.filter((g) => g.key !== 'end').map((g) => {
        const r = props.game.rounds[g.key as RoundKey];
        return { title: g.title, points: r.score, max: r.max };
    }),
);
</script>

<template>
    <div class="final">
        <h2 style="font-size: 40px">{{ auth.user?.name ? `${auth.user.name}, your` : 'Your' }} final score</h2>
        <p class="big" data-testid="final-score">{{ game.total }}<span> / {{ game.max }}</span></p>
        <table class="tbl">
            <thead>
                <tr><th>Game</th><th>Points</th><th>Max</th></tr>
            </thead>
            <tbody>
                <tr v-for="r in rows" :key="r.title">
                    <td>{{ r.title }}</td><td><b>{{ r.points }}</b></td><td>{{ r.max }}</td>
                </tr>
                <tr><td>Total</td><td>{{ game.total }}</td><td>{{ game.max }}</td></tr>
            </tbody>
        </table>
        <p style="margin: 18px 0 0">
            <button class="primary" :disabled="store.loading" @click="store.start()">Play again with new letters</button>
        </p>
    </div>
</template>
