<script setup lang="ts">
import { computed } from 'vue';
import VersusNotice from '../../../kit/VersusNotice.vue';
import { GAMES } from '../../../stores/game';
import type { DuelState, RoundKey } from '../../../types';
import BaseButton from '../../../ui/BaseButton.vue';
import { registry } from '../registry';

// The result of a battle, for both players and for the history's detail page: the headline (the winner, a draw, or
// "Abandoned"), the reason when the battle ended by a forfeit or a disconnect, both totals and the score of each round
// for both players. A Rematch button follows a finished battle (`rematch`, hidden for the history's detail). While the
// battle is still running and this player reached Full Time it is the waiting state instead of the result: both
// totals as they stand and the finish countdown. The state is the server's DuelState: scores and names, never answers.

const props = withDefaults(
    defineProps<{
        duel: DuelState;
        /** Server clock minus browser clock, in ms (the countdown runs on server time). */
        offset: number;
        /** Show the Rematch button (a finished battle only). */
        rematch?: boolean;
        /** A Rematch invite is being sent, or one is open. */
        busy?: boolean;
    }>(),
    { rematch: true, busy: false },
);

const emit = defineEmits<{ rematch: [] }>();

const result = computed(() => props.duel.result);
const finished = computed(() => props.duel.status === 'finished' && result.value !== null);

/** The name of a player of this battle by id (the forfeiting or winning player). */
function nameOf(id: number | null): string | null {
    if (id === null) return null;
    if (props.duel.me.id === id) return props.duel.me.name;
    return props.duel.opponent.id === id ? props.duel.opponent.name : null;
}

const winner = computed(() => nameOf(result.value?.winner_id ?? null));

const headline = computed(() => {
    const r = result.value;
    if (!r) return '';
    if (r.outcome === 'abandoned') return 'Abandoned';
    return winner.value ? `${winner.value} wins.` : 'Draw.';
});

const reason = computed(() => {
    const r = result.value;
    if (!r) return '';
    if (r.reason === 'abandoned') return 'Both players disconnected.';
    const who = nameOf(r.forfeited_by);
    if (!who) return '';
    if (r.reason === 'forfeit') return `${who} forfeited.`;
    return r.reason === 'disconnect' ? `${who} disconnected.` : '';
});

/** The rounds both players have, in play order. */
const rows = computed(() =>
    GAMES.filter((g): g is (typeof GAMES)[number] & { key: RoundKey } => g.key !== 'end' && props.duel.me.rounds[g.key as RoundKey] !== undefined).map((g) => ({
        key: g.key,
        title: g.title,
        kit: registry[g.key].kit,
        mine: props.duel.me.rounds[g.key]?.score ?? 0,
        theirs: props.duel.opponent.rounds[g.key]?.score ?? 0,
    })),
);

const waiting = computed(() => props.duel.status === 'active' && props.duel.me.finished);
const winnerId = computed(() => result.value?.winner_id ?? null);
</script>

<template>
    <section class="vr" data-testid="versus-result" aria-labelledby="vr-headline">
        <template v-if="finished">
            <h2 id="vr-headline" class="vr-headline t-display" data-testid="versus-headline">{{ headline }}</h2>
            <p v-if="reason" class="vr-reason" data-testid="versus-reason">{{ reason }}</p>
        </template>
        <template v-else>
            <h2 id="vr-headline" class="vr-headline t-display">{{ waiting ? 'Full Time' : 'Battle in progress' }}</h2>
            <VersusNotice
                v-if="waiting && duel.finish_deadline_at_ms !== null"
                kind="deadline"
                role="waiting"
                :name="duel.opponent.name"
                :until-ms="duel.finish_deadline_at_ms"
                :offset="offset"
            />
        </template>

        <div class="vr-totals">
            <div class="vr-total vr-total--me" :data-winner="winnerId === duel.me.id" data-testid="versus-total-me">
                <span class="vr-name" :title="duel.me.name">{{ duel.me.name }}</span>
                <span class="vr-points t-number">{{ duel.me.total }}</span>
            </div>
            <div class="vr-total" :data-winner="winnerId === duel.opponent.id" data-testid="versus-total-opponent">
                <span class="vr-name" :title="duel.opponent.name">{{ duel.opponent.name }}</span>
                <span class="vr-points t-number">{{ duel.opponent.total }}</span>
            </div>
        </div>

        <table class="vr-rounds" data-testid="versus-rounds">
            <caption class="sr-only">
                Score per round
            </caption>
            <thead>
                <tr>
                    <th scope="col">Round</th>
                    <th scope="col" class="vr-num" :title="duel.me.name">{{ duel.me.name }}</th>
                    <th scope="col" class="vr-num" :title="duel.opponent.name">{{ duel.opponent.name }}</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="row in rows" :key="row.key" :data-testid="`versus-round-${row.key}`" :style="{ '--kit': `var(${row.kit})` }">
                    <th scope="row" class="vr-round">{{ row.title }}</th>
                    <td class="vr-num t-number" data-side="me">{{ row.mine }}</td>
                    <td class="vr-num t-number" data-side="opponent">{{ row.theirs }}</td>
                </tr>
            </tbody>
        </table>

        <BaseButton v-if="rematch && finished" size="lg" icon="RotateCcw" :busy="busy" data-testid="versus-rematch" @click="emit('rematch')">Rematch</BaseButton>
    </section>
</template>

<style scoped>
@layer game {
    .vr {
        display: grid;
        align-content: start;
        gap: 16px;
        width: 100%;
        max-width: 560px;
        margin: 0 auto;
        padding: 20px 16px;
    }

    /* A winner's name is one unbroken word at worst (30 characters): it wraps anywhere rather than run out. */
    .vr-headline {
        margin: 0;
        font-size: var(--fs-40);
        font-weight: 900;
        overflow-wrap: anywhere;
    }

    .vr-reason {
        margin: 0;
        color: var(--c-mute);
        font-weight: 600;
        overflow-wrap: anywhere;
    }

    .vr-totals {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 12px;
    }

    .vr-total {
        display: grid;
        gap: 4px;
        min-width: 0;
        padding: 12px 14px;
        border: 2px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
    }

    .vr-total[data-winner='true'] {
        border-color: var(--c-floodlight);
    }

    .vr-name {
        overflow: hidden;
        color: var(--c-mute);
        font: 600 var(--fs-14) / 1.2 var(--font-text);
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .vr-points {
        font-size: var(--fs-64);
        line-height: 1;
    }

    .vr-total--me .vr-points {
        color: var(--c-you);
    }

    .vr-rounds {
        width: 100%;
        border-collapse: collapse;
        table-layout: fixed;
    }

    .vr-rounds th,
    .vr-rounds td {
        padding: 10px 6px;
        border-bottom: 1px solid var(--c-line);
        text-align: left;
        font: 600 var(--fs-14) / 1.2 var(--font-text);
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .vr-rounds thead th {
        color: var(--c-mute);
    }

    .vr-round {
        border-left: 4px solid var(--kit);
        padding-left: 10px;
    }

    .vr-rounds tbody .vr-round {
        color: var(--c-chalk);
    }

    .vr-rounds .vr-num {
        width: 28%;
        text-align: right;
    }

    .vr-rounds td.vr-num {
        font-size: var(--fs-20);
    }
}
</style>
