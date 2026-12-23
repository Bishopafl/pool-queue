@extends('layouts.table')

@section('title', 'Queue — Pool Queue')

@section('content')

    @foreach ($liveGames as $game)
        <a class="tm-live" href="{{ route('games.show', $game) }}">
            <span class="tm-live__tag"><span class="tm-dot" aria-hidden="true"></span>On the table</span>
            <span class="tm-live__names">{{ $game->sideLabel('a') }} <span>vs</span> {{ $game->sideLabel('b') }}</span>
            <span class="tm-live__meta">{{ $game->gameTypeLabel() }} · {{ $game->playModeLabel() }} · open the table →</span>
        </a>
    @endforeach

    <a class="tm-btn tm-btn--primary tm-btn--xl" href="{{ route('games.create') }}">
        {{ $liveGames->isEmpty() ? 'Rack a game' : 'Rack another game' }}
    </a>

    <section class="tm-panel" aria-labelledby="next-title">
        <h2 id="next-title">Up next <span class="tm-panel__count">{{ $entries->count() }} waiting</span></h2>

        @if ($entries->isEmpty())
            <p class="tm-hint">Nobody is waiting.</p>
        @else
            <ol class="tm-queue">
                @foreach ($entries as $entry)
                    <li class="tm-queue__row {{ $loop->first ? 'is-next' : '' }}">
                        <span class="tm-queue__pos" aria-hidden="true">{{ $loop->iteration }}</span>
                        <span class="tm-queue__name">
                            {{ $entry->displayName() }}
                            @if ($loop->first)<small>First up</small>@elseif ($entry->players->count() === 2)<small>Pair</small>@endif
                        </span>
                        <span class="tm-queue__actions">
                            <form method="POST" action="{{ route('queue.start', $entry) }}" data-guard>
                                @csrf
                                <button type="submit" class="tm-btn tm-btn--sm">Rack up</button>
                            </form>
                            <form method="POST" action="{{ route('queue.move', $entry) }}" data-guard>
                                @csrf
                                <input type="hidden" name="direction" value="up">
                                <button type="submit" class="tm-btn tm-btn--icon" aria-label="Move {{ $entry->displayName() }} up" @disabled($loop->first)>↑</button>
                            </form>
                            <form method="POST" action="{{ route('queue.move', $entry) }}" data-guard>
                                @csrf
                                <input type="hidden" name="direction" value="down">
                                <button type="submit" class="tm-btn tm-btn--icon" aria-label="Move {{ $entry->displayName() }} down" @disabled($loop->last)>↓</button>
                            </form>
                            <form method="POST" action="{{ route('queue.destroy', $entry) }}" data-guard>
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="tm-btn tm-btn--icon tm-btn--danger" aria-label="Remove {{ $entry->displayName() }} from the queue">×</button>
                            </form>
                        </span>
                    </li>
                @endforeach
            </ol>
        @endif
    </section>

    <section class="tm-panel" aria-labelledby="add-title">
        <h2 id="add-title">Add to the queue</h2>

        @if ($players->isEmpty())
            <a class="tm-btn" href="{{ route('players.index') }}">Add players first</a>
        @else
            <form method="POST" action="{{ route('queue.store') }}" class="tm-form" data-guard>
                @csrf
                <p class="tm-hint">Pick one player, or two to wait as a pair.</p>
                <div class="tm-roster">
                    @foreach ($players as $player)
                        <label class="tm-choice">
                            <input type="checkbox" name="player_ids[]" value="{{ $player->id }}">
                            <span>{{ $player->short_name }}</span>
                        </label>
                    @endforeach
                </div>
                <label class="tm-field">Team name (optional)
                    <input type="text" name="label" maxlength="60" placeholder="e.g. The Chalk Dusters">
                </label>
                <button type="submit" class="tm-btn tm-btn--primary tm-btn--xl">Add to queue</button>
            </form>
        @endif
    </section>

    @if ($recentGames->isNotEmpty())
        <section class="tm-panel" aria-labelledby="recent-title">
            <h2 id="recent-title">Last five <a class="tm-panel__count" href="{{ route('games.index') }}">All history</a></h2>
            <ul class="tm-results">
                @foreach ($recentGames as $game)
                    @php $loser = $game->loserSide(); @endphp
                    <li>
                        <strong>{{ $game->winner_side ? $game->sideLabel($game->winner_side) : '—' }}</strong>
                        beat {{ $loser ? $game->sideLabel($loser) : '—' }}
                        @if ($game->isTally() && $game->winner_side)
                            <span class="tm-results__score">{{ $game->score($game->winner_side) }}–{{ $loser ? $game->score($loser) : 0 }}</span>
                        @endif
                        <small>{{ optional($game->completed_at)->diffForHumans() }}</small>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

@endsection
