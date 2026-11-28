<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { api, errorMessage } from '../api';
import TitleBand from '../components/TitleBand.vue';
import { GAMES } from '../stores/game';
import type { RoundKey } from '../types';

interface Item {
    id: number;
    score: number;
    max: number;
    finished_at: string | null;
    rounds: Partial<Record<RoundKey, number>>;
}
interface Page {
    data: Item[];
    current_page: number;
    last_page: number;
    total: number;
}

const page = ref<Page | null>(null);
const error = ref('');
const columns = GAMES.filter((g) => g.key !== 'end') as { key: RoundKey; title: string }[];
const date = (iso: string | null) =>
    iso ? new Date(iso).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '';

async function load(n = 1): Promise<void> {
    try {
        page.value = (await api.get<Page>('/me/games', { params: { page: n } })).data;
    } catch (e) {
        error.value = errorMessage(e, 'Could not load your games.');
    }
}

onMounted(() => load());
</script>

<template>
    <TitleBand new-game />
    <div class="page">
        <div class="final">
            <h2 style="font-size: 40px">My games</h2>
            <p v-if="error" class="empty">{{ error }}</p>
            <p v-else-if="page === null" class="empty">Loading…</p>
            <p v-else-if="!page.data.length" class="empty">No finished games yet.</p>
            <template v-else>
                <div style="overflow-x: auto">
                    <table class="tbl">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th v-for="c in columns" :key="c.key">{{ c.title }}</th>
                                <th>Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="g in page.data" :key="g.id" data-testid="game-card">
                                <td>{{ date(g.finished_at) }}</td>
                                <td v-for="c in columns" :key="c.key">{{ g.rounds[c.key] ?? 0 }}</td>
                                <td data-testid="game-score"><b>{{ g.score }}</b> / {{ g.max }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div v-if="page.last_page > 1" class="pager">
                    <button :disabled="page.current_page <= 1" @click="load(page.current_page - 1)">Newer</button>
                    <button :disabled="page.current_page >= page.last_page" @click="load(page.current_page + 1)">Older</button>
                </div>
            </template>
            <p style="margin: 18px 0 0"><RouterLink to="/" custom v-slot="{ navigate }"><button class="primary" @click="navigate">Back to the game</button></RouterLink></p>
        </div>
    </div>
</template>
