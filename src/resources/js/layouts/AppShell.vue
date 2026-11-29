<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import Icon, { type IconName } from '../ui/Icon.vue';

// The frame of every signed-in screen: one <nav> (a bottom bar below 1024 px, a left rail from 1024 px) and the page.
// The match (/play, route meta `match`) has no bottom bar and brings its own <main>; from 1024 px it keeps the rail.
// Account is the fourth nav link: the Account page (/account) has the name, the Sound switch and "Log out".

const route = useRoute();

const match = computed(() => route.meta.match === true);
// Browsers without view transitions fade the page with a Vue <Transition> instead.
const fallback = typeof document.startViewTransition !== 'function';

const links: { to: string; label: string; icon: IconName }[] = [
    { to: '/', label: 'Home', icon: 'Home' },
    { to: '/leaderboard', label: 'Leaderboard', icon: 'Trophy' },
    { to: '/history', label: 'My games', icon: 'History' },
    { to: '/account', label: 'Account', icon: 'User' },
];
</script>

<template>
    <div class="shell" :class="[match ? 'floodlit-dim shell--match' : 'floodlit']">
        <nav class="shell-nav" data-testid="app-nav" aria-label="Main">
            <RouterLink v-for="l in links" :key="l.to" :to="l.to" class="shell-item">
                <Icon :name="l.icon" :size="24" />
                <span class="shell-label">{{ l.label }}</span>
            </RouterLink>
        </nav>

        <component :is="match ? 'div' : 'main'" class="shell-page">
            <RouterView v-slot="{ Component }">
                <Transition v-if="fallback" name="shell-fade" mode="out-in">
                    <div :key="String(route.name)">
                        <component :is="Component" />
                    </div>
                </Transition>
                <component :is="Component" v-else />
            </RouterView>
        </component>
    </div>
</template>

<style scoped>
@layer kit {
    .shell {
        --nav-h: 64px;
        --rail-w: 112px;
        min-height: 100dvh;
    }

    /* Bottom bar below 1024 px: on the bottom edge, above the home indicator. */
    .shell-nav {
        position: fixed;
        z-index: 20;
        right: 0;
        bottom: 0;
        left: 0;
        display: flex;
        padding: 0 env(safe-area-inset-right) env(safe-area-inset-bottom) env(safe-area-inset-left);
        border-top: 1px solid var(--c-line);
        background: var(--c-night-2);
        /* Its own transition group: the bar stays put while the page changes. */
        view-transition-name: app-nav;
    }

    .shell--match .shell-nav {
        display: none;
    }

    .shell-item {
        flex: 1 1 0;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        gap: 2px;
        min-height: var(--nav-h);
        margin: 0;
        padding: 6px 4px;
        border: 0;
        border-radius: 0;
        background: transparent;
        color: var(--c-mute);
        font: 600 var(--fs-12) / 1.1 var(--font-text);
        text-decoration: none;
        cursor: pointer;
    }

    .shell-item[aria-current='page'] {
        color: var(--c-floodlight);
    }

    .shell-label {
        max-width: 100%;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    /* Room for the bar. */
    .shell-page {
        max-width: 960px;
        margin: 0 auto;
        padding: 16px max(16px, env(safe-area-inset-right)) calc(var(--nav-h) + env(safe-area-inset-bottom) + 24px)
            max(16px, env(safe-area-inset-left));
    }

    /* The match page brings its own <main> and layout. */
    .shell--match .shell-page {
        max-width: none;
        margin: 0;
        padding: 0;
    }

    .shell-fade-enter-active,
    .shell-fade-leave-active {
        transition: opacity var(--dur-quick) var(--ease-out);
    }

    .shell-fade-enter-from,
    .shell-fade-leave-to {
        opacity: 0;
    }

    /* Left rail from 1024 px, on every page of the shell and on the match. */
    @media (min-width: 1024px) {
        .shell {
            padding-left: var(--rail-w);
        }

        .shell-nav,
        .shell--match .shell-nav {
            top: 0;
            right: auto;
            bottom: 0;
            display: flex;
            flex-direction: column;
            justify-content: flex-start;
            gap: 4px;
            width: var(--rail-w);
            padding: 24px 8px 24px max(8px, env(safe-area-inset-left));
            border-top: 0;
            border-right: 1px solid var(--c-line);
        }

        .shell-item {
            flex: 0 0 auto;
            min-height: 72px;
            border-radius: var(--r-tile);
        }

        .shell-item:hover {
            background: var(--c-line);
        }

        .shell-page {
            padding-bottom: 32px;
            padding-top: 24px;
        }

        .shell--match .shell-page {
            padding: 0;
        }
    }
}
</style>
