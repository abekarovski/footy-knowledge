<script setup lang="ts">
// Connections glyph: two dots joined by a line.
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
        <line x1="6" y1="18" x2="18" y2="6" stroke-width="3" />
        <circle cx="6" cy="18" r="4" />
        <circle cx="18" cy="6" r="4" />
    </svg>
</template>
