<script setup lang="ts">
import { GAMES, useGame } from '../stores/game';

const emit = defineEmits<{ select: [index: number] }>();
const store = useGame();
</script>

<template>
    <nav class="tabs" role="tablist">
        <button v-for="(g, i) in GAMES" :key="g.key" role="tab" :aria-selected="store.tab === i" @click="emit('select', i)">
            {{ g.title }}
        </button>
    </nav>
</template>
