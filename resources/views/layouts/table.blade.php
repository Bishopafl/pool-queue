<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#0b1917">
    <title>@yield('title', 'Pool Queue')</title>
    <link rel="stylesheet" href="{{ asset('css/table.css') }}?v=2026-12-23">
    <script src="{{ asset('js/table.js') }}?v=2026-12-23" defer></script>
</head>
<body class="tm">
<main class="tm-shell">

    <header class="tm-top">
        <a class="tm-brand" href="{{ route('home') }}">
            <span class="tm-eight" aria-hidden="true"><span>8</span></span>
            Pool Queue
        </a>

        <details class="tm-menu">
            <summary class="tm-btn tm-btn--ghost tm-btn--sm">Menu</summary>
            <nav class="tm-menu__panel" aria-label="Main">
                <a href="{{ route('home') }}">Table</a>
                <a href="{{ route('queue.index') }}">Queue</a>
                <a href="{{ route('games.index') }}">History</a>
                <a href="{{ route('leaderboard.index') }}">Records</a>
                <a href="{{ route('players.index') }}">Players</a>
                <a href="{{ route('games.create') }}">New game</a>
                <button type="button" class="tm-wake" data-wake hidden aria-pressed="false">Keep screen on</button>
            </nav>
        </details>
    </header>

    <p class="tm-notice" role="status" aria-live="polite">{{ session('status') }}</p>

    @if ($errors->any())
        <ul class="tm-errors" role="alert">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif

    @yield('content')

</main>
</body>
</html>
