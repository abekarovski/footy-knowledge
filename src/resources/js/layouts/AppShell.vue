<script setup lang="ts">
import { computed, ref, useId } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { push } from '../composables/toasts';
import { useAuth } from '../stores/auth';
import { useGame } from '../stores/game';
import { useSettings } from '../stores/settings';
import BaseButton from '../ui/BaseButton.vue';
import Icon, { type IconName } from '../ui/Icon.vue';
import Sheet from '../ui/Sheet.vue';

// The frame of every signed-in screen: one <nav> (a bottom bar below 1024 px, a left rail from 1024 px) and the page.
// The match (/play and /games/:key/play, route meta `match`) has no bottom bar and brings its own <main>; from 1024 px
// it keeps the rail. Account opens a sheet with the player's name and "Log out".

const auth = useAuth();
const game = useGame();
const settings = useSettings();
const route = useRoute();
const router = useRouter();

const match = computed(() => route.meta.match === true);
const accountOpen = ref(false);
const soundLabelId = useId();
const loggingOut = ref(false);
// Browsers without view transitions fade the page with a Vue <Transition> instead.
const fallback = typeof document.startViewTransition !== 'function';

// `section`: the link is current on its own path and every path under it (Games on /games/quickfire/leaderboard);
// the others only on their own path, as RouterLink marks them.
const links: { to: string; label: string; icon: IconName; section?: boolean }[] = [
    { to: '/', label: 'Home', icon: 'Home' },
    { to: '/games', label: 'Games', icon: 'LayoutGrid', section: true },
    { to: '/leaderboard', label: 'Leaderboard', icon: 'Trophy' },
    { to: '/history', label: 'My games', icon: 'History' },
];

function current(l: (typeof links)[number], exact: boolean): 'page' | undefined {
    const on = l.section ? route.path === l.to || route.path.startsWith(`${l.to}/`) : exact;
    return on ? 'page' : undefined;
}

async function logout(): Promise<void> {
    loggingOut.value = true;
    try {
        await auth.logout();
    } catch {
        push('Could not log out. Try again.', 'error');
        return;
    } finally {
        loggingOut.value = false;
    }
    accountOpen.value = false;
    game.clear();
    await router.push({ name: 'login' });
}
</script>

<template>
    <div class="shell" :class="[match ? 'floodlit-dim shell--match' : 'floodlit']">
        <nav class="shell-nav" data-testid="app-nav" aria-label="Main">
            <RouterLink v-for="l in links" :key="l.to" v-slot="{ href, navigate, isExactActive }" :to="l.to" custom>
                <a :href="href" class="shell-item" :aria-current="current(l, isExactActive)" @click="navigate">
                    <Icon :name="l.icon" :size="24" />
                    <span class="shell-label">{{ l.label }}</span>
                </a>
            </RouterLink>
            <button type="button" class="shell-item" @click="accountOpen = true">
                <Icon name="User" :size="24" />
                <span class="shell-label">Account</span>
            </button>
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

        <Sheet :open="accountOpen" title="Account" @close="accountOpen = false">
            <p class="account-label">Signed in as</p>
            <p class="account-name t-display" data-testid="account-name">{{ auth.user?.name }}</p>
            <button
                type="button"
                role="switch"
                class="sound-switch"
                :aria-checked="settings.sound"
                :aria-labelledby="soundLabelId"
                @click="settings.setSound(!settings.sound)"
            >
                <Icon :name="settings.sound ? 'Volume2' : 'VolumeX'" :size="24" />
                <span :id="soundLabelId" class="sound-label">Sound</span>
                <span class="sound-state" aria-hidden="true">{{ settings.sound ? 'On' : 'Off' }}</span>
            </button>
            <template #actions>
                <BaseButton variant="secondary" icon="LogOut" :busy="loggingOut" @click="logout">Log out</BaseButton>
            </template>
        </Sheet>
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
        /* Five items share 360 px: 72 px each, 68 px for "Leaderboard". */
        padding: 6px 2px;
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

    .account-label {
        margin: 0;
        color: var(--c-mute);
        font: 600 var(--fs-14) / 1.3 var(--font-text);
    }

    .account-name {
        margin: 4px 0 0;
        font-size: var(--fs-28);
        overflow-wrap: anywhere;
    }

    .sound-switch {
        display: flex;
        align-items: center;
        gap: 12px;
        width: 100%;
        min-height: 48px;
        margin: 16px 0 0;
        padding: 8px 14px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-tile);
        background: transparent;
        color: var(--c-chalk);
        font: 600 var(--fs-16) / 1.2 var(--font-text);
        text-align: left;
        cursor: pointer;
    }

    .sound-label {
        flex: 1 1 auto;
    }

    .sound-state {
        color: var(--c-mute);
        font: 800 italic var(--fs-14) / 1 var(--font-display);
        letter-spacing: 0.04em;
        text-transform: uppercase;
    }

    .sound-switch[aria-checked='true'] {
        border-color: var(--c-floodlight);
    }

    .sound-switch[aria-checked='true'] .sound-state {
        color: var(--c-floodlight);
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
