<script setup lang="ts">
defineProps<{ head: string; end?: boolean }>();
</script>

<template>
    <div class="status" :class="{ end }" aria-live="polite">
        <div class="who" data-testid="status-head">{{ head }}</div>
        <div v-if="$slots.buttons" class="btns"><slot name="buttons" /></div>
        <p><slot /></p>
    </div>
</template>
