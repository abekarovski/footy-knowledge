<script setup lang="ts">
import { computed } from 'vue';
import type { MeStats, ScoreBucket } from '../../types';
import { KIT, ORDER, title } from './gameKit';
import { OUTCOME_LABELS } from './outcome';

// The overview of the Stats page, from GET /api/me/stats: the match totals with the percentile and the histogram of the
// match scores, the battle totals, the figures per game and the form (the last battles, newest first). The figures per
// game count matches; the accuracy beside them counts single plays too. A guest has no battles: no totals of them and
// no form.

const props = defineProps<{ stats: MeStats; guest: boolean }>();

const dash = (value: number | null): string => (value === null ? '-' : String(value));
const decimal = (value: number | null): string => (value === null ? '-' : value.toFixed(1));
const accuracy = (value: number | null): string => (value === null ? 'No guesses yet' : `${value.toFixed(1)} %`);
const range = (b: ScoreBucket): string => (b.from === b.to ? `${b.from}` : `${b.from} to ${b.to}`);
const histLabel = computed(() => `Match scores. ${props.stats.histogram.map((b) => `${range(b)}: ${b.count}`).join(', ')}`);
// The fullest bucket is 60 of the chart's 64 high; an empty one stays a 1 high line.
const bars = computed(() => {
    const buckets = props.stats.histogram;
    const most = Math.max(...buckets.map((b) => b.count));
    return buckets.map((b) => ({ ...b, height: b.count === 0 ? 1 : Math.max(2, Math.round((b.count / most) * 60)) }));
});
</script>

<template>
    <div class="so">
        <div class="so-card" data-testid="stats-matches">
            <h3 class="so-title t-display">Matches</h3>
            <dl class="so-figures so-figures--matches">
                <div data-testid="stat-played">
                    <dt>Played</dt>
                    <dd class="t-number">{{ stats.played }}</dd>
                </div>
                <div data-testid="stat-best">
                    <dt>Best</dt>
                    <dd class="t-number">{{ dash(stats.best) }}</dd>
                </div>
                <div data-testid="stat-average">
                    <dt>Average</dt>
                    <dd class="t-number">{{ decimal(stats.average) }}</dd>
                </div>
                <div data-testid="stat-points">
                    <dt>Points</dt>
                    <dd class="t-number">{{ stats.points }}</dd>
                </div>
            </dl>
            <p v-if="stats.percentile !== null" class="so-percentile" data-testid="my-percentile">Better than {{ stats.percentile }} % of players</p>
            <h4 class="so-subtitle t-display">Match scores</h4>
            <svg
                class="so-chart"
                role="img"
                data-testid="my-histogram"
                :aria-label="histLabel"
                :viewBox="`0 0 ${bars.length * 10} 64`"
                preserveAspectRatio="none"
            >
                <rect
                    v-for="(b, i) in bars"
                    :key="b.from"
                    data-testid="hist-bucket"
                    :class="{ 'is-empty': !b.count }"
                    :x="i * 10 + 1"
                    :y="64 - b.height"
                    width="8"
                    :height="b.height"
                />
            </svg>
            <p class="so-axis" aria-hidden="true">
                <span>{{ stats.histogram[0]?.from }}</span>
                <span>{{ stats.histogram[stats.histogram.length - 1]?.to }}</span>
            </p>
        </div>

        <div v-if="!guest" class="so-card" data-testid="stats-versus">
            <h3 class="so-title t-display">Versus</h3>
            <dl class="so-figures so-figures--versus">
                <div>
                    <dt>Played</dt>
                    <dd class="t-number">{{ stats.versus.played }}</dd>
                </div>
                <div>
                    <dt>Won</dt>
                    <dd class="t-number">{{ stats.versus.won }}</dd>
                </div>
                <div>
                    <dt>Drawn</dt>
                    <dd class="t-number">{{ stats.versus.drawn }}</dd>
                </div>
                <div>
                    <dt>Lost</dt>
                    <dd class="t-number">{{ stats.versus.lost }}</dd>
                </div>
                <div data-testid="stat-win-rate">
                    <dt>Win rate</dt>
                    <dd class="t-number">{{ stats.versus.win_rate === null ? '-' : `${stats.versus.win_rate} %` }}</dd>
                </div>
                <div>
                    <dt>Points</dt>
                    <dd class="t-number">{{ stats.versus.points }}</dd>
                </div>
            </dl>
        </div>

        <div class="so-card" data-testid="stats-per-game">
            <h3 class="so-title t-display">Per game</h3>
            <ul class="so-games">
                <li v-for="key in ORDER" :key="key" class="so-game" :style="{ '--kit': KIT[key].colour }" :data-testid="`game-stat-${key}`">
                    <component :is="KIT[key].glyph" :size="20" class="so-glyph" />
                    <span class="so-game-title">{{ title(key) }}</span>
                    <span class="so-game-accuracy" :class="{ 'is-none': stats.per_game[key].accuracy === null }" data-testid="game-stat-accuracy">{{
                        accuracy(stats.per_game[key].accuracy)
                    }}</span>
                    <span class="so-game-figures">
                        <span data-testid="game-stat-played">{{ stats.games[key].plays }} played</span>
                        <span data-testid="game-stat-best">Best {{ dash(stats.games[key].best) }} / {{ stats.games[key].max }}</span>
                        <span data-testid="game-stat-average">Avg {{ decimal(stats.games[key].average) }} / {{ stats.games[key].max }}</span>
                    </span>
                </li>
            </ul>
        </div>

        <div v-if="!guest" class="so-card" data-testid="stats-form">
            <h3 class="so-title t-display">Form</h3>
            <p v-if="!stats.form.length" class="so-empty">No battles yet.</p>
            <ol v-else class="so-form">
                <li v-for="(outcome, i) in stats.form" :key="i" class="so-outcome t-display" data-testid="form-item" :data-outcome="outcome">
                    {{ OUTCOME_LABELS[outcome] }}
                </li>
            </ol>
        </div>
    </div>
</template>

<style scoped>
@layer kit {
    .so {
        display: grid;
        grid-template-columns: minmax(0, 1fr);
        gap: 12px;
    }

    .so-card {
        display: grid;
        grid-template-columns: minmax(0, 1fr);
        gap: 12px;
        padding: 14px 16px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
    }

    .so-title {
        margin: 0;
        font-size: var(--fs-20);
    }

    .so-subtitle {
        margin: 0;
        font-size: var(--fs-16);
    }

    .so-figures {
        display: grid;
        gap: 12px 8px;
        margin: 0;
        text-align: center;
    }

    .so-figures--matches {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .so-figures--versus {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }

    .so-figures dt {
        color: var(--c-mute);
        font-size: var(--fs-12);
        text-transform: uppercase;
    }

    .so-figures dd {
        margin: 4px 0 0;
        font-size: var(--fs-28);
    }

    .so-percentile {
        margin: 0;
        color: var(--c-you);
        font-weight: 600;
    }

    .so-chart {
        display: block;
        width: 100%;
        height: 64px;
    }

    .so-chart rect {
        fill: var(--c-you);
    }

    .so-chart rect.is-empty {
        fill: var(--c-line);
    }

    .so-axis {
        display: flex;
        justify-content: space-between;
        margin: -6px 0 0;
        color: var(--c-mute);
        font-size: var(--fs-12);
        font-variant-numeric: tabular-nums;
    }

    .so-games {
        margin: 0;
        padding: 0;
        list-style: none;
    }

    /* Title and accuracy on the first line, plays, best and average under them. */
    .so-game {
        display: grid;
        grid-template-columns: 20px minmax(0, 1fr) auto;
        grid-template-areas:
            'glyph title accuracy'
            'glyph figures figures';
        align-content: center;
        align-items: center;
        column-gap: 12px;
        min-height: 48px;
        padding: 6px 0;
        border-top: 1px solid var(--c-line);
        font-size: var(--fs-14);
        line-height: 1.4;
    }

    .so-glyph {
        grid-area: glyph;
        color: var(--kit);
    }

    .so-game-title {
        grid-area: title;
        font-weight: 600;
    }

    .so-game-accuracy {
        grid-area: accuracy;
        font-variant-numeric: tabular-nums;
        text-align: right;
        white-space: nowrap;
    }

    /* Wraps on the narrowest phones instead of overflowing. */
    .so-game-figures {
        display: flex;
        flex-wrap: wrap;
        grid-area: figures;
        column-gap: 8px;
        color: var(--c-mute);
        font-size: var(--fs-12);
        font-variant-numeric: tabular-nums;
        white-space: nowrap;
    }

    .so-game-accuracy.is-none,
    .so-empty {
        color: var(--c-mute);
    }

    .so-empty {
        margin: 0;
    }

    .so-form {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        margin: 0;
        padding: 0;
        list-style: none;
    }

    .so-outcome {
        padding: 8px 10px;
        border: 1px solid currentColor;
        border-radius: var(--r-chip);
        font-size: var(--fs-16);
    }

    .so-outcome[data-outcome='win'] {
        color: var(--c-turf);
    }

    .so-outcome[data-outcome='loss'],
    .so-outcome[data-outcome='forfeit'] {
        color: var(--c-red);
    }

    .so-outcome[data-outcome='draw'] {
        color: var(--c-mute);
    }

    @media (min-width: 480px) {
        .so-figures--matches {
            grid-template-columns: repeat(4, minmax(0, 1fr));
        }
    }
}
</style>
