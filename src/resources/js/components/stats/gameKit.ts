import type { Component } from 'vue';
import { GAMES } from '../../stores/game';
import type { RoundKey } from '../../types';
import AssociationsGlyph from '../games/associations/Glyph.vue';
import ConnectionsGlyph from '../games/connections/Glyph.vue';
import LongestWordGlyph from '../games/longest-word/Glyph.vue';
import QuickfireGlyph from '../games/quickfire/Glyph.vue';
import StepByStepGlyph from '../games/step-by-step/Glyph.vue';

// The five games as the Stats page draws them: play order, kit colour, glyph and title.

export const ORDER: RoundKey[] = ['longest_word', 'connections', 'quickfire', 'steps', 'associations'];

export const KIT: Record<RoundKey, { colour: string; glyph: Component }> = {
    longest_word: { colour: 'var(--kit-longest-word)', glyph: LongestWordGlyph },
    connections: { colour: 'var(--kit-connections)', glyph: ConnectionsGlyph },
    quickfire: { colour: 'var(--kit-quickfire)', glyph: QuickfireGlyph },
    steps: { colour: 'var(--kit-steps)', glyph: StepByStepGlyph },
    associations: { colour: 'var(--kit-associations)', glyph: AssociationsGlyph },
};

export const title = (key: RoundKey): string => GAMES.find((g) => g.key === key)?.title ?? key;
