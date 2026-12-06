<script setup lang="ts">
import LegalPage from '../components/LegalPage.vue';

// The privacy policy (/privacy, open to guests: Google's OAuth review reads it). Every statement matches the code:
// the tables and fields in the list, the scopes Socialite's Google provider asks for (no override in app/), and what
// App\Accounts\AccountDeleter::delete() removes. "Playing without an account" is the guest player: POST /api/guest and
// the 30 days of App\Console\Commands\GuestsPrune. "Who sees what" names what GET /api/friends/{user}/stats shows a
// friend (ranked plays only). A change to any of them changes this text and its date.
</script>

<template>
    <LegalPage title="Privacy policy" updated="6 December 2026">
        <section aria-labelledby="privacy-stored">
            <h2 id="privacy-stored">What we store</h2>
            <ul>
                <li><strong>Email address.</strong> To log you in and to find you when someone sends a friend request.</li>
                <li><strong>Name.</strong> Shown to other players, on leaderboards and in duels.</li>
                <li>
                    <strong>Password.</strong> Stored only as a hash. An account that uses only Google sign-in has no
                    password.
                </li>
                <li>
                    <strong>Google account id.</strong> For an account that uses Google sign-in: the id Google gives
                    your Google account, kept to recognise you on your next sign-in.
                </li>
                <li>
                    <strong>Game results.</strong> Your matches and single games with each round's state and score, and
                    every answer you give.
                </li>
                <li><strong>Leaderboard entries.</strong> The scores of your finished games, with your name.</li>
                <li><strong>Duels.</strong> The duels you play, with both players' scores.</li>
                <li>
                    <strong>Content problem reports.</strong> What you send with "Report a problem".
                </li>
                <li><strong>Word suggestions.</strong> The words you suggest for the game.</li>
                <li>
                    <strong>Friends.</strong> Your friends, the friend requests you send and receive, and your
                    notifications.
                </li>
                <li>
                    <strong>Sign-in session data.</strong> A session id, your IP address, your browser's user agent
                    and the time of your last activity, plus the "Keep me logged in" cookie if you turn that on.
                </li>
                <li>
                    <strong>Playing without an account.</strong> When you open the app without an account we create a
                    guest player for your browser: no name and no email address, only your games, answers, scores and
                    suggested words, the time of your last visit, session data and a cookie that keeps you the same
                    guest. Guest scores are never shown to other players. A guest that is not used for 30 days is
                    deleted with its games. When you sign up in the same browser, the guest's games become your
                    account's.
                </li>
            </ul>
            <p>
                Your browser also keeps a few settings whose contents never leave your device: the sound setting, the last tab
                you had open in a game, which game intros you have seen, and, for the length of one Google round trip,
                the email you typed on the Account page, and a copy of the offline screen with two font files, so a
                page opened without network shows it.
            </p>
            <p>
                While we look into pages that stay blank on some phones, each page load also sends a short technical
                report to our server log: the page's address (the path only, nothing after it), how far the page
                loaded, which of the site's files and requests loaded and how long they took, the addresses of the
                files in the site's offline copies and the state of its service worker, the addresses and rule counts
                of its stylesheets, any error messages, your browser's user agent, whether the app is installed,
                whether the browser is online and the tab visible, a random code that ties the parts of one report
                together, and the names (never the contents) of the site's cookies, stored settings and offline
                copies. On iPhone and iPad page loads, and on any page that has not started after a few seconds, the
                page also fetches the app's files again to check them and reports how each was delivered (the cache
                status, age and request id the host reports, its size and a short fingerprint made from the first
                characters of a hash of its contents). Your browser keeps the most recent report, and each page load
                replaces it; a report that could not be sent stays with it and goes out with the next page load.
            </p>
        </section>

        <section aria-labelledby="privacy-seen">
            <h2 id="privacy-seen">Who sees what</h2>
            <p>
                Your name and your scores show on the leaderboards. A player you duel sees the duel and both scores.
                Your friends see your name, your player id, how many matches you have played, your best and average
                match score, your best score in each game played on its own and the result of the battles between the
                two of you; games you played as a guest before signing up are left out. A friend request can be sent
                to your email address or your player id; the player who sends it sees your name, never your email
                address.
            </p>
        </section>

        <section aria-labelledby="privacy-google">
            <h2 id="privacy-google">Google sign-in</h2>
            <p>
                Google sign-in requests only the openid, email and profile scopes. We use your Google account id, your
                email address, whether Google has verified it, and your name to create your account or sign you in. We
                do not store any token from Google and we do not read anything else from your Google account.
            </p>
        </section>

        <section aria-labelledby="privacy-sharing">
            <h2 id="privacy-sharing">Sharing</h2>
            <p>
                Your data is not sold and not shared with third parties for advertising. The site shows no ads.
                Cloudflare, which delivers the site, adds its Web Analytics script, which counts page views without
                cookies.
            </p>
        </section>

        <section aria-labelledby="privacy-delete">
            <h2 id="privacy-delete">Deleting your account</h2>
            <p>
                You delete your account yourself on the Account page (/account) with "Delete account". That removes
                your games and their answers, your leaderboard entries, your content problem reports and word
                suggestions, your friends, friend requests and notifications, your sign-in sessions and the link to
                your Google account. The account itself stays as "Deleted player", without your email address, your
                password or your "Keep me logged in" cookie. Duels stay for the other player with both scores, without
                your answers.
            </p>
        </section>

        <section aria-labelledby="privacy-contact">
            <h2 id="privacy-contact">Contact</h2>
            <p>Questions about your data go to:</p>
            <a href="mailto:aleks.bekjarovski@gmail.com">aleks.bekjarovski@gmail.com</a>
        </section>

        <section aria-labelledby="privacy-changes">
            <h2 id="privacy-changes">Changes</h2>
            <p>The date at the top of this page shows when it last changed.</p>
        </section>
    </LegalPage>
</template>
