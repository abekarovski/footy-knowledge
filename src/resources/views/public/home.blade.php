{{-- The landing page a visitor gets at / (SpaController), inside #app: it reads without JavaScript, and app.ts leaves
     it in place while the API knows no player. Static game texts only. --}}
<main class="pub floodlit" data-public>
    <h1 class="pub-brand t-display">Footy Knowledge</h1>
    <p class="pub-lead">{{ \App\Seo\SitePages::HOME_DESCRIPTION }}</p>
    <nav class="pub-cta" aria-label="Start">
        <a class="pub-btn pub-btn--primary" href="/play">Play</a>
        <a class="pub-btn" href="/login">Log in</a>
        <a class="pub-btn" href="/register">Register</a>
    </nav>
    <ul class="pub-games">
        @foreach ($games as $key => $game)
        <li class="pub-card">
            <h2 class="pub-game t-display"><a href="/games/{{ $key }}">{{ $game['title'] }}</a></h2>
            <p>{{ $game['description'] }}</p>
        </li>
        @endforeach
    </ul>
    @include('public.legal')
</main>
