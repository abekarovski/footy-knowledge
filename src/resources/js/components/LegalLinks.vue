<script setup lang="ts">
// The two links to the legal pages (Log in, Register, Account and the foot of the legal pages themselves). Plain
// router links: /privacy and /terms are open routes, so they work for guests and signed-in players alike.
</script>

<template>
    <nav class="legal-links" aria-label="Legal">
        <RouterLink to="/privacy">Privacy policy</RouterLink>
        <RouterLink to="/terms">Terms of service</RouterLink>
    </nav>
</template>

<style scoped>
@layer kit {
    .legal-links {
        display: flex;
        flex-wrap: wrap;
        justify-content: center;
        column-gap: 20px;
    }

    .legal-links a {
        display: inline-flex;
        align-items: center;
        min-height: 48px;
        padding: 0 4px;
        color: var(--c-floodlight);
        font-weight: 600;
    }
}
</style>
