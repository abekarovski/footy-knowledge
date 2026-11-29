<script setup lang="ts">
// Associations glyph: a 2x2 grid of fields around the final answer in the centre.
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
        <rect x="2" y="2" width="7" height="7" rx="1.75" />
        <rect x="15" y="2" width="7" height="7" rx="1.75" />
        <rect x="2" y="15" width="7" height="7" rx="1.75" />
        <rect x="15" y="15" width="7" height="7" rx="1.75" />
        <circle cx="12" cy="12" r="3" />
    </svg>
</template>
