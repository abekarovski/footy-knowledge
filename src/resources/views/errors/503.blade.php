<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
    <meta name="theme-color" content="#0a0e1a">
    <link rel="icon" type="image/svg+xml" href="/icons/icon.svg">
    <title>Footy Knowledge: coming soon</title>
    {{-- The maintenance page (issue #20). Standalone: no Vite build, no app, no session. Tokens inlined from
         tokens.css; fonts, ground and heading as in base.css, served from public/fonts. --}}
    <style>
{!! file_get_contents(resource_path('css/tokens.css')) !!}
        @font-face {
            font-family: 'Barlow Condensed';
            font-style: italic;
            font-display: swap;
            font-weight: 800;
            src: url('/fonts/barlow-condensed-latin-800-italic.woff2') format('woff2');
            unicode-range: U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+0304, U+0308, U+0329, U+2000-206F, U+20AC, U+2122, U+2191, U+2193, U+2212, U+2215, U+FEFF, U+FFFD;
        }
        @font-face {
            font-family: 'Barlow';
            font-style: normal;
            font-display: swap;
            font-weight: 400;
            src: url('/fonts/barlow-latin-400-normal.woff2') format('woff2');
            unicode-range: U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+0304, U+0308, U+0329, U+2000-206F, U+20AC, U+2122, U+2191, U+2193, U+2212, U+2215, U+FEFF, U+FFFD;
        }

        @layer reset {
            *,
            *::before,
            *::after {
                box-sizing: border-box;
            }

            body {
                margin: 0;
            }
        }

        @layer base {
            body {
                min-height: 100dvh;
                background: var(--c-night);
                color: var(--c-chalk);
                font: 400 var(--fs-16) / 1.5 var(--font-text);
                -webkit-font-smoothing: antialiased;
                overflow-x: clip;
            }

            main {
                display: grid;
                place-content: center;
                gap: 16px;
                min-height: 100dvh;
                padding: 24px max(16px, env(safe-area-inset-right)) 24px max(16px, env(safe-area-inset-left));
                text-align: center;
            }

            h1 {
                margin: 0;
                font-family: var(--font-display);
                font-size: var(--fs-40);
                font-style: italic;
                font-weight: 800;
                line-height: 1;
                text-transform: uppercase;
                letter-spacing: 0.01em;
            }

            p {
                margin: 0;
                color: var(--c-mute);
                font-size: var(--fs-20);
            }
        }
    </style>
</head>
<body>
    <main>
        <h1>Footy Knowledge</h1>
        <p>The quiz is in development and coming soon.</p>
    </main>
</body>
</html>
