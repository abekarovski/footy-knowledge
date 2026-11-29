<script setup lang="ts">
import { registry, roundOrder } from '../components/games/registry';
import type { RoundKey } from '../types';

// Games: the five games in play order, each to play on its own (/games/:key/play) or to open its best, history and
// leaderboard (/games/:key). Everything comes from the registry; the page makes no API call.

const keys = roundOrder(null).filter((k): k is RoundKey => k !== 'end');
</script>

<template>
    <section class="games">
        <h1 class="games-title t-display">Games</h1>
        <p class="games-lead">Play any game on its own. Each one keeps its own best and leaderboard.</p>

        <ul class="games-list">
            <li
                v-for="key in keys"
                :key="key"
                class="games-card"
                data-testid="games-card"
                :data-game="key"
                :style="{ '--kit': `var(${registry[key].kit})` }"
            >
                <div class="games-head">
                    <span class="games-glyph"><component :is="registry[key].glyph" :size="28" /></span>
                    <h2 class="games-name t-display">{{ registry[key].title }}</h2>
                </div>
                <p class="games-desc">{{ registry[key].description }}</p>
                <div class="games-actions">
                    <RouterLink :to="`/games/${key}/play`" class="games-play">
                        <span class="games-play-face">Play<span class="sr-only"> {{ registry[key].title }}</span></span>
                    </RouterLink>
                    <RouterLink :to="`/games/${key}`" class="games-more">
                        Best and history<span class="sr-only"> for {{ registry[key].title }}</span>
                    </RouterLink>
                </div>
            </li>
        </ul>
    </section>
</template>

<style scoped>
@layer kit {
    .games {
        display: grid;
        align-content: start;
        gap: 20px;
        width: 100%;
        max-width: 640px;
        margin: 0 auto;
        padding: 20px 16px;
    }

    .games-title {
        margin: 0;
        font-size: var(--fs-40);
        font-weight: 900;
    }

    .games-lead {
        margin: -12px 0 0;
        color: var(--c-mute);
    }

    .games-list {
        display: grid;
        gap: 12px;
        margin: 0;
        padding: 0;
        list-style: none;
    }

    .games-card {
        display: grid;
        gap: 10px;
        padding: 14px 16px 16px;
        border: 1px solid var(--c-line);
        border-left: 4px solid var(--kit);
        border-radius: var(--r-card);
        background: var(--c-night-2);
    }

    .games-head {
        display: flex;
        align-items: center;
        gap: 12px;
    }

    .games-glyph {
        display: grid;
        flex: none;
        place-items: center;
        width: 44px;
        height: 44px;
        border-radius: var(--r-tile);
        background: color-mix(in srgb, var(--kit) 18%, var(--c-night));
        color: var(--kit);
    }

    .games-name {
        margin: 0;
        font-size: var(--fs-28);
        overflow-wrap: anywhere;
    }

    .games-desc {
        margin: 0;
        color: var(--c-mute);
        font-size: var(--fs-14);
        line-height: 1.4;
    }

    .games-actions {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 8px 16px;
    }

    /* Play as a link: the same face on a 4 px lip as the primary BaseButton, in the game's kit colour. */
    .games-play {
        position: relative;
        display: flex;
        flex-direction: column;
        min-width: 120px;
        min-height: 52px;
        padding: 0 0 4px;
        border-radius: var(--r-tile);
        color: var(--c-night);
        font: italic 800 var(--fs-20) / 1.05 var(--font-display);
        letter-spacing: 0.02em;
        text-decoration: none;
        text-transform: uppercase;
        -webkit-tap-highlight-color: transparent;
        touch-action: manipulation;
    }

    .games-play::before {
        content: '';
        position: absolute;
        right: 0;
        bottom: 0;
        left: 0;
        height: calc(var(--r-tile) + 4px);
        border-radius: 0 0 var(--r-tile) var(--r-tile);
        background: color-mix(in srgb, var(--kit) 55%, #000);
        transform-origin: 50% 100%;
        transition: transform var(--dur-instant) var(--ease-out);
    }

    .games-play-face {
        position: relative;
        display: grid;
        flex: 1;
        place-items: center;
        padding: 8px 20px;
        border-radius: var(--r-tile);
        background: var(--kit);
        white-space: nowrap;
        transition: transform var(--dur-instant) var(--ease-out);
    }

    .games-play:active .games-play-face {
        transform: translateY(3px);
    }

    .games-play:active::before {
        transform: scaleY(0.8333);
    }

    .games-more {
        display: inline-flex;
        align-items: center;
        min-height: 48px;
        padding: 0 4px;
        color: var(--c-you);
        font-weight: 600;
        text-decoration: none;
    }
}
</style>
