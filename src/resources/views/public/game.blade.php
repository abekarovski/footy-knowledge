{{-- The page of one game a visitor gets at /games/<key> (SpaController), inside #app: it reads without JavaScript, and
     app.ts leaves it in place while the API knows no player. Static game texts only. --}}
<main class="pub floodlit" data-public>
    <a class="pub-brand t-display" href="/">Footy Knowledge</a>
    <article class="pub-card">
        <h1 class="pub-title t-display">{{ $game['title'] }}</h1>
        <p class="pub-rule">{{ $game['description'] }}</p>
        <nav class="pub-cta" aria-label="Start">
            <a class="pub-btn pub-btn--primary" href="/games/{{ $key }}/play">Play</a>
            <a class="pub-btn" href="/login">Log in</a>
            <a class="pub-btn" href="/register">Register</a>
        </nav>
    </article>
    <nav class="pub-more" aria-label="Games">
        @foreach ($games as $otherKey => $other)
        @if ($otherKey !== $key)
        <a href="/games/{{ $otherKey }}">{{ $other['title'] }}</a>
        @endif
        @endforeach
    </nav>
    @include('public.legal')
</main>
