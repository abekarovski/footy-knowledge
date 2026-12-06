<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { api, status } from '../api';
import { ORDER, title } from '../components/stats/gameKit';
import type { FriendStats } from '../types';
import BaseButton from '../ui/BaseButton.vue';
import Icon from '../ui/Icon.vue';
import Skeleton from '../ui/Skeleton.vue';

// A friend's profile (/friends/:id, inside the app shell): the caller's figures next to the friend's (the battle record
// of the pair, matches played, best and average match, best single play per game). A player who is not a friend (also an
// unknown id) gets "This player is not in your friends." and no figures.

const props = defineProps<{ id: number }>();

const NONE = 'No play yet';

interface Row {
    id: string;
    label: string;
    you: string;
    friend: string;
}

interface Group {
    id: string;
    label: string;
    rows: Row[];
}

const stats = ref<FriendStats | null>(null);
const missing = ref(false);
const failed = ref(false);

// Only the newest request writes: vue-router keeps this page's instance between two friends.
let loads = 0;

async function load(): Promise<void> {
    const mine = ++loads;
    missing.value = false;
    failed.value = false;
    stats.value = null;
    try {
        const data = (await api.get<FriendStats>(`/friends/${props.id}/stats`)).data;
        if (mine === loads) stats.value = data;
    } catch (e) {
        if (mine !== loads) return;
        if (status(e) === 404) missing.value = true;
        else failed.value = true;
    }
}

watch(() => props.id, load, { immediate: true });

const value = (n: number | null): string => (n === null ? NONE : String(n));

const groups = computed<Group[]>(() => {
    const s = stats.value;
    if (!s) return [];
    const v = s.versus;
    return [
        {
            id: 'versus',
            label: 'Versus',
            rows: [
                { id: 'battles', label: 'Battles', you: String(v.played), friend: String(v.played) },
                { id: 'won', label: 'Won', you: String(v.won), friend: String(v.lost) },
                { id: 'drawn', label: 'Drawn', you: String(v.drawn), friend: String(v.drawn) },
                { id: 'lost', label: 'Lost', you: String(v.lost), friend: String(v.won) },
            ],
        },
        {
            id: 'matches',
            label: 'Matches',
            rows: [
                {
                    id: 'matches-played',
                    label: 'Matches played',
                    you: String(s.you.matches.played),
                    friend: String(s.friend.matches.played),
                },
                { id: 'best-match', label: 'Best match', you: value(s.you.matches.best), friend: value(s.friend.matches.best) },
                {
                    id: 'average-match',
                    label: 'Average match',
                    you: value(s.you.matches.average),
                    friend: value(s.friend.matches.average),
                },
            ],
        },
        {
            id: 'singles',
            label: 'Single games',
            rows: ORDER.map((key) => {
                const cell = (single: { max: number; best: number | null }): string =>
                    single.best === null ? NONE : `${single.best} / ${single.max}`;
                return { id: key, label: title(key), you: cell(s.you.singles[key]), friend: cell(s.friend.singles[key]) };
            }),
        },
    ];
});
</script>

<template>
    <section class="fp" data-testid="friend-profile">
        <RouterLink to="/friends" class="fp-back" data-testid="back-to-friends">
            <Icon name="ChevronLeft" :size="20" />
            <span>Back to Friends</span>
        </RouterLink>

        <p v-if="missing" class="fp-card fp-text" data-testid="friend-missing">This player is not in your friends.</p>

        <div v-else-if="failed" class="fp-retry">
            <p class="fp-retry-text">Something went wrong</p>
            <BaseButton variant="secondary" icon="RotateCcw" @click="load">Try again</BaseButton>
        </div>

        <div v-else-if="stats === null" class="fp-loading" data-testid="loading" aria-busy="true">
            <Skeleton shape="block" height="48px" />
            <Skeleton v-for="i in 5" :key="i" shape="block" height="44px" />
        </div>

        <template v-else>
            <h1 class="fp-title t-display">{{ stats.friend.name }}</h1>

            <table class="fp-card fp-table" data-testid="friend-stats">
                <thead>
                    <tr>
                        <td></td>
                        <th scope="col" class="fp-you">You</th>
                        <th scope="col">{{ stats.friend.name }}</th>
                    </tr>
                </thead>
                <tbody v-for="g in groups" :key="g.id">
                    <tr>
                        <th colspan="3" scope="rowgroup" class="fp-group t-display">{{ g.label }}</th>
                    </tr>
                    <tr v-for="r in g.rows" :key="r.id" :data-testid="`row-${r.id}`">
                        <th scope="row">{{ r.label }}</th>
                        <td :class="['t-number', { 'fp-none': r.you === NONE }]" data-testid="cell-you">{{ r.you }}</td>
                        <td :class="['t-number', { 'fp-none': r.friend === NONE }]" data-testid="cell-friend">{{ r.friend }}</td>
                    </tr>
                </tbody>
            </table>
        </template>
    </section>
</template>

<style scoped>
@layer kit {
    .fp {
        display: grid;
        gap: 20px;
        max-width: 640px;
        margin: 0 auto;
    }

    .fp-back {
        display: inline-flex;
        align-items: center;
        justify-self: start;
        gap: 4px;
        min-height: 48px;
        margin: 0 0 -12px;
        padding: 0 8px 0 0;
        color: var(--c-you);
        font-weight: 600;
        text-decoration: none;
    }

    .fp-card {
        padding: 14px 16px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
    }

    .fp-title {
        margin: 0;
        font-size: var(--fs-40);
        font-weight: 900;
        overflow-wrap: anywhere;
    }

    .fp-text {
        margin: 0;
        color: var(--c-mute);
        overflow-wrap: anywhere;
    }

    .fp-retry {
        display: grid;
        justify-items: center;
        gap: 16px;
        padding: 32px 16px;
    }

    .fp-retry-text {
        margin: 0;
        font: 800 italic var(--fs-28) / 1.1 var(--font-display);
        text-transform: uppercase;
    }

    .fp-loading {
        display: grid;
        gap: 12px;
    }

    .fp-table {
        width: 100%;
        table-layout: fixed;
        border-collapse: separate;
        border-spacing: 0;
    }

    .fp-table th:first-child,
    .fp-table td:first-child {
        width: 40%;
    }

    .fp-table th,
    .fp-table td {
        padding: 10px 4px;
        border-top: 1px solid var(--c-line);
        text-align: left;
        font-weight: 400;
        overflow-wrap: anywhere;
    }

    .fp-table thead tr:first-child th,
    .fp-table thead tr:first-child td {
        border-top: 0;
    }

    .fp-table thead th {
        font-weight: 600;
    }

    .fp-table td,
    .fp-table thead th:not(:first-child) {
        text-align: right;
    }

    .fp-table .fp-you {
        color: var(--c-you);
    }

    .fp-table .fp-group {
        padding-top: 16px;
        font-size: var(--fs-20);
        font-weight: 800;
        text-align: left;
    }

    .fp-table .fp-none {
        color: var(--c-mute);
        font-size: var(--fs-14);
    }
}
</style>
