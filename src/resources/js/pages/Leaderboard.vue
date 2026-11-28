<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { api, errorMessage } from '../api';
import TitleBand from '../components/TitleBand.vue';

interface Row {
    rank: number;
    game_id: number;
    name: string;
    score: number;
    max: number;
    finished_at: string | null;
}

const rows = ref<Row[] | null>(null);
const error = ref('');
const date = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }) : '');

onMounted(async () => {
    try {
        rows.value = (await api.get<{ data: Row[] }>('/leaderboard')).data.data;
    } catch (e) {
        error.value = errorMessage(e, 'Could not load the leaderboard.');
    }
});
</script>

<template>
    <TitleBand new-game />
    <div class="page">
        <div class="final">
            <h2 style="font-size: 40px">Leaderboard</h2>
            <p v-if="error" class="empty">{{ error }}</p>
            <p v-else-if="rows === null" class="empty">Loading…</p>
            <p v-else-if="!rows.length" class="empty">No finished games yet. Be the first.</p>
            <table v-else class="tbl">
                <thead>
                    <tr><th>#</th><th style="text-align: left">Player</th><th>Score</th><th>Date</th></tr>
                </thead>
                <tbody>
                    <tr v-for="r in rows" :key="r.game_id" data-testid="leaderboard-row">
                        <td>{{ r.rank }}</td>
                        <td style="text-align: left">{{ r.name }}</td>
                        <td data-testid="leaderboard-score"><b>{{ r.score }}</b> / {{ r.max }}</td>
                        <td>{{ date(r.finished_at) }}</td>
                    </tr>
                </tbody>
            </table>
            <p style="margin: 18px 0 0"><RouterLink to="/" custom v-slot="{ navigate }"><button class="primary" @click="navigate">Back to the game</button></RouterLink></p>
        </div>
    </div>
</template>
