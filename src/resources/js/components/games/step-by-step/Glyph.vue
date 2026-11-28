<script setup lang="ts">
// Step by Step glyph: a staircase of three steps.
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
        <path d="M2 21.5V16h6.5v-5.5H15V5h7v16.5z" />
    </svg>
</template>
