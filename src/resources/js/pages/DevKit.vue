<script setup lang="ts">
import type { Component } from 'vue';

// The local-only kit page (/dev/kit, see router.ts): every section file in ./devkit, in file name order. Each
// section file shows its parts in every state; this page only stacks them and indexes them.
const files = import.meta.glob<{ default: Component }>('./devkit/*.vue', { eager: true });

interface Section {
    id: string;
    name: string;
    component: Component;
}

const sections: Section[] = Object.keys(files)
    .sort()
    .map((path) => {
        const name = path.replace(/^.*\//, '').replace(/\.vue$/, '');
        return {
            id: name.replace(/([a-z0-9])([A-Z])/g, '$1-$2').toLowerCase(),
            name,
            component: files[path].default,
        };
    });
</script>

<template>
    <div class="devkit floodlit">
        <header class="devkit-head">
            <h1 class="t-display">Dev kit</h1>
            <nav v-if="sections.length" aria-label="Sections">
                <ul class="devkit-index">
                    <li v-for="s in sections" :key="s.id">
                        <a :href="`#${s.id}`">{{ s.name }}</a>
                    </li>
                </ul>
            </nav>
            <p v-else class="devkit-empty">No sections yet.</p>
        </header>
        <main>
            <section v-for="s in sections" :id="s.id" :key="s.id" :aria-label="s.name" class="devkit-section">
                <component :is="s.component" />
            </section>
        </main>
    </div>
</template>

<style scoped>
@layer kit {
    .devkit {
        min-height: 100dvh;
        padding: 24px 16px 64px;
    }

    .devkit-head,
    .devkit-section {
        max-width: 1100px;
        margin-inline: auto;
    }

    .devkit-head h1 {
        margin: 0 0 16px;
        font-size: var(--fs-40);
        color: var(--c-chalk);
    }

    .devkit-index {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        margin: 0;
        padding: 0;
        list-style: none;
    }

    .devkit-index a {
        display: inline-flex;
        align-items: center;
        min-height: 48px;
        padding: 0 16px;
        border: 1px solid var(--c-line);
        border-radius: var(--r-chip);
        background: var(--c-night-2);
        color: var(--c-chalk);
        font-weight: 600;
        text-decoration: none;
    }

    .devkit-empty {
        margin: 0;
        color: var(--c-mute);
    }

    .devkit-section {
        margin-top: 40px;
        padding-top: 24px;
        border-top: 1px solid var(--c-line);
        scroll-margin-top: 16px;
    }
}
</style>
