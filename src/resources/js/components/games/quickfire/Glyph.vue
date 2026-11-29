<script setup lang="ts">
// Quickfire glyph: a lightning bolt.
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
        <path d="M14 1.5 3.5 14H11l-1.5 8.5L20.5 10H13z" />
    </svg>
</template>
