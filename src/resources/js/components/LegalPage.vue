<script setup lang="ts">
import LegalLinks from './LegalLinks.vue';

// The frame of the two legal pages (pages/Privacy.vue, pages/Terms.vue): the brand link, the title, the date of the
// last change and the sections in the default slot (an h2 with paragraphs or a list each). It sits outside the app
// shell, like Log in and Register, so it works for a guest and starts no realtime connection.
defineProps<{ title: string; updated: string }>();
</script>

<template>
    <main class="legal floodlit">
        <RouterLink class="legal-brand t-display" to="/">Footy Knowledge</RouterLink>
        <article class="legal-card">
            <h1 class="legal-title t-display">{{ title }}</h1>
            <p class="legal-updated">Last updated {{ updated }}</p>
            <slot />
        </article>
        <LegalLinks />
    </main>
</template>

<style scoped>
@layer kit {
    .legal {
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 12px;
        width: 100%;
        min-height: 100dvh;
        padding: max(24px, env(safe-area-inset-top)) max(16px, env(safe-area-inset-right)) max(24px, env(safe-area-inset-bottom))
            max(16px, env(safe-area-inset-left));
        overflow-x: clip;
    }

    .legal-brand {
        display: inline-flex;
        align-items: center;
        min-height: 48px;
        color: var(--c-floodlight);
        font-size: var(--fs-28);
        text-decoration: none;
    }

    .legal-card {
        width: 100%;
        max-width: 720px;
        padding: 24px 20px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-card);
        background: var(--c-night-2);
        overflow-wrap: anywhere;
    }

    .legal-title {
        margin: 0 0 8px;
        font-size: var(--fs-40);
    }

    .legal-updated {
        margin: 0;
        color: var(--c-mute);
    }

    .legal-card :deep(h2) {
        margin: 28px 0 8px;
        font-family: var(--font-display);
        font-size: var(--fs-28);
        font-weight: 800;
        font-style: italic;
        text-transform: uppercase;
    }

    .legal-card :deep(p),
    .legal-card :deep(ul) {
        margin: 8px 0 0;
    }

    .legal-card :deep(ul) {
        padding-left: 22px;
    }

    .legal-card :deep(a) {
        display: flex;
        align-items: center;
        min-height: 48px;
        color: var(--c-floodlight);
        font-weight: 600;
    }

    @media (min-width: 640px) {
        .legal-card {
            padding: 32px 28px;
        }
    }
}
</style>
