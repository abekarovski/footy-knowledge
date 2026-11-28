import { defineAsyncComponent, type Component } from 'vue';
import { GAMES } from '../../stores/game';
import type { Game, RoundKey } from '../../types';

/** One round as the match shell, the rail and the boards know it. */
export interface RoundEntry {
    title: string;
    /** The rule text (GAMES in stores/game.ts). */
    description: string;
    /** The round's colour: the name of its CSS custom property (tokens.css). */
    kit: `--kit-${string}`;
    glyph: Component;
    /** The board, loaded on demand. */
    load: () => Promise<{ default: Component }>;
}

function describe(key: RoundKey): Pick<RoundEntry, 'title' | 'description'> {
    const g = GAMES.find((x) => x.key === key)!;
    return { title: g.title, description: g.description ?? '' };
}

/** Keyed by the API's round key. Adding a round to the app starts here. */
export const registry: Record<RoundKey, RoundEntry> = {
    longest_word: {
        ...describe('longest_word'),
        kit: '--kit-longest-word',
        glyph: defineAsyncComponent(() => import('./longest-word/Glyph.vue')),
        load: () => import('./longest-word/LongestWordBoard.vue'),
    },
    connections: {
        ...describe('connections'),
        kit: '--kit-connections',
        glyph: defineAsyncComponent(() => import('./connections/Glyph.vue')),
        load: () => import('./connections/ConnectionsBoard.vue'),
    },
    quickfire: {
        ...describe('quickfire'),
        kit: '--kit-quickfire',
        glyph: defineAsyncComponent(() => import('./quickfire/Glyph.vue')),
        load: () => import('./quickfire/QuickfireBoard.vue'),
    },
    steps: {
        ...describe('steps'),
        kit: '--kit-steps',
        glyph: defineAsyncComponent(() => import('./step-by-step/Glyph.vue')),
        load: () => import('./step-by-step/StepByStepBoard.vue'),
    },
    associations: {
        ...describe('associations'),
        kit: '--kit-associations',
        glyph: defineAsyncComponent(() => import('./associations/Glyph.vue')),
        load: () => import('./associations/AssociationsBoard.vue'),
    },
};

/** The rounds of a game in play order (the API's order, only those the app has a board for), then Full Time. */
export function roundOrder(game: Game | null): (RoundKey | 'end')[] {
    const keys = Object.keys(game ? game.rounds : registry).filter((k): k is RoundKey => Object.hasOwn(registry, k));
    return [...keys, 'end'];
}

/** The tab after `key` in play order; Full Time after the last round. */
export function nextRound(game: Game | null, key: RoundKey | 'end'): RoundKey | 'end' {
    const order = roundOrder(game);
    return order[order.indexOf(key) + 1] ?? 'end';
}

/** The button text for `nextRound`: "Next: Connections", or "See your result" before Full Time. */
export function nextLabel(game: Game | null, key: RoundKey | 'end'): string {
    const next = nextRound(game, key);
    return next === 'end' ? 'See your result' : `Next: ${registry[next].title}`;
}
