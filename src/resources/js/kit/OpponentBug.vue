<script setup lang="ts">
// The opponent bug: the opponent's plate in a battle, a sibling of ScoreBug but turned around and in the
// floodlight colour, so the two never read alike. The opponent's name, their total, and one pip per round that fills
// when they have finished it. No maximum (it would reveal nothing the player does not know, but the plate stays
// narrow). `compact` is the narrow-short HUD size; `away` dims the plate while the opponent is disconnected.
// It shows what the server sends, nothing else: names, a total and which rounds are done.

export interface OpponentRound {
    /** The round's API key, e.g. "quickfire". */
    key: string;
    /** The round's title, e.g. "Quickfire", used in the pip's accessible name. */
    label: string;
    done: boolean;
}

withDefaults(
    defineProps<{
        name: string;
        total: number;
        rounds: OpponentRound[];
        compact?: boolean;
        away?: boolean;
    }>(),
    { compact: false, away: false },
);

/** The kit colour token of a round's pip; an unknown key falls back to the floodlight. */
const KIT: Record<string, string> = {
    longest_word: '--kit-longest-word',
    connections: '--kit-connections',
    quickfire: '--kit-quickfire',
    steps: '--kit-steps',
    associations: '--kit-associations',
};

function pipKit(key: string): string {
    return `var(${KIT[key] ?? '--c-floodlight'})`;
}
</script>

<template>
    <div
        class="kit-opp"
        :class="{ 'kit-opp--compact': compact, 'kit-opp--away': away }"
        data-testid="opponent-bug"
        :data-compact="compact ? 'true' : 'false'"
        :data-away="away ? 'true' : 'false'"
    >
        <div class="kit-opp-plate">
            <span class="kit-opp-score t-number" data-testid="opponent-score">{{ total }}</span>
            <span class="kit-opp-name t-display" data-testid="opponent-name" :title="name">{{ name }}</span>
            <span v-if="away" class="sr-only">, disconnected</span>
        </div>
        <div class="kit-opp-pips" role="group" aria-label="Opponent's rounds">
            <span
                v-for="round in rounds"
                :key="round.key"
                class="kit-opp-pip"
                role="img"
                :aria-label="`${round.label}: ${round.done ? 'finished' : 'not finished'}`"
                :data-testid="`opponent-round-${round.key}`"
                :data-done="round.done ? 'true' : 'false'"
                :style="{ '--pip-kit': pipKit(round.key) }"
            />
        </div>
    </div>
</template>

<style scoped>
@layer kit {
    .kit-opp {
        display: inline-grid;
        justify-items: end;
        gap: 4px;
        max-width: 100%;
        transition: opacity var(--dur-quick) var(--ease-out);
    }

    .kit-opp--away {
        opacity: 0.55;
    }

    /* The plate is the own bug turned around: the total first, then the name, on a floodlight edge. */
    .kit-opp-plate {
        display: flex;
        align-items: stretch;
        max-width: 100%;
        border: 1px solid var(--c-line);
        border-right: 4px solid var(--c-floodlight);
        border-radius: var(--r-chip);
        overflow: hidden;
        background: var(--c-night-2);
        box-shadow: 0 4px 0 color-mix(in srgb, var(--c-night) 70%, #000);
    }

    .kit-opp-score {
        display: flex;
        align-items: baseline;
        flex: none;
        padding: 8px 12px;
        background: var(--c-night);
        border-right: 1px solid var(--c-line);
        color: var(--c-floodlight);
        font-size: var(--fs-28);
        white-space: nowrap;
    }

    /* A block (not flex) box, so a long name ends in an ellipsis; centred in the plate by align-self. */
    .kit-opp-name {
        align-self: center;
        min-width: 0;
        padding: 8px 12px;
        overflow: hidden;
        color: var(--c-chalk);
        font-size: var(--fs-20);
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .kit-opp-pips {
        display: flex;
        gap: 4px;
        padding-right: 4px;
    }

    /* A done round is a filled pip in the round's kit colour; an open one is an outline. */
    .kit-opp-pip {
        width: 12px;
        height: 12px;
        border: 2px solid var(--pip-kit);
        border-radius: 50%;
        background: transparent;
    }

    .kit-opp-pip[data-done='true'] {
        background: var(--pip-kit);
    }

    .kit-opp--compact .kit-opp-plate {
        box-shadow: none;
    }

    .kit-opp--compact .kit-opp-score {
        padding: 2px 8px;
        font-size: var(--fs-20);
    }

    .kit-opp--compact .kit-opp-name {
        padding: 2px 8px;
        font-size: var(--fs-14);
    }

    .kit-opp--compact .kit-opp-pip {
        width: 8px;
        height: 8px;
        border-width: 1px;
    }

    .kit-opp--compact .kit-opp-pips {
        gap: 3px;
    }

    @media (prefers-reduced-motion: reduce) {
        .kit-opp {
            transition-duration: var(--dur-fade);
        }
    }
}
</style>
