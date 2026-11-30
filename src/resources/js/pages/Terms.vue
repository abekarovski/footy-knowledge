<script setup lang="ts">
import LegalPage from '../components/LegalPage.vue';

// The terms of service (/terms, open to guests). The four sections are what Google's OAuth review and the issue ask
// for; the text stays short and plain.
</script>

<template>
    <LegalPage title="Terms of service" updated="30 November 2026">
        <section aria-labelledby="terms-use">
            <h2 id="terms-use">Acceptable use</h2>
            <p>Play the game as a person, fairly. Do not:</p>
            <ul>
                <li>play with bots or other automated tools, scrape the site or attack it;</li>
                <li>try to read answers before the game reveals them;</li>
                <li>pick a name that is offensive or that pretends to be someone else (names show on leaderboards).</li>
            </ul>
        </section>

        <section aria-labelledby="terms-warranty">
            <h2 id="terms-warranty">No warranty</h2>
            <p>
                Footy Knowledge is provided as is, without any warranty. It can be unavailable at times, and its
                questions and answers can contain errors. If you find one, use "Report a problem".
            </p>
        </section>

        <section aria-labelledby="terms-termination">
            <h2 id="terms-termination">Account termination</h2>
            <p>
                You can delete your account at any time on the Account page (/account). An account that breaks these
                terms can be removed.
            </p>
        </section>

        <section aria-labelledby="terms-changes">
            <h2 id="terms-changes">Changes to these terms</h2>
            <p>We can change these terms. The date at the top of this page shows when they last changed.</p>
        </section>
    </LegalPage>
</template>
