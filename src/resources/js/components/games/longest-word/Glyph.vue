<script setup lang="ts">
// Longest Word glyph: letter tiles, three in a row with one stacked on the middle.
// Own SVG on a 24 grid in currentColor, so the kit colour of the parent tints it. Hidden from assistive
// technology unless a title labels it.
withDefaults(defineProps<{ size?: number; title?: string }>(), { size: 24, title: undefined });
</script>

<template>
    <svg
        xmlns="http://www.w3.org/2000/svg"
        viewBox="0 0 24 24"
        :width="size"
        :height="size"
        fill="currentColor"
        stroke="currentColor"
        stroke-width="0"
        stroke-linecap="round"
        stroke-linejoin="round"
        :role="title ? 'img' : undefined"
        :aria-hidden="title ? undefined : 'true'"
        :aria-label="title || undefined"
        focusable="false"
    >
        <title v-if="title">{{ title }}</title>
        <rect x="1.5" y="13" width="6.5" height="6.5" rx="1.5" />
        <rect x="8.75" y="13" width="6.5" height="6.5" rx="1.5" />
        <rect x="16" y="13" width="6.5" height="6.5" rx="1.5" />
        <rect x="8.75" y="4.5" width="6.5" height="6.5" rx="1.5" />
    </svg>
</template>
