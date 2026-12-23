@extends('layouts.table')

@section('title', ($game->isLive() ? 'On the table' : 'Game') . ' — Pool Queue')

@section('content')
@php
    $groupsGame = $game->usesGroups();
    $open = $game->tableIsOpen();
    $label = fn (string $side) => $game->sideLabel($side);
    $groupName = fn (?string $g) => $g === 'solids' ? 'Solids' : ($g === 'stripes' ? 'Stripes' : 'Open');
@endphp

{{-- ===================== Game over ===================== --}}
@if (! $game->isLive())
    @php
        $winner = $game->winner_side;
        $loser = $game->loserSide();
        $winnerIds = $winner ? $game->sidePlayers($winner)->pluck('id')->join(',') : '';
        $streakNow = $winner && $game->championDefended() ? $game->win_streak + 1 : 1;
    @endphp

    <section class="tm-over" aria-labelledby="over-title">
        <p class="tm-kicker">{{ $game->isCompleted() ? 'Rack over' : ucfirst($game->status) }}</p>
        <h1 id="over-title" class="tm-over__title">
            @if ($winner)
                @if ($streakNow >= 2)<span aria-hidden="true">👑 </span>@endif{{ $label($winner) }} won
            @else
                No result
            @endif
        </h1>
        <p class="tm-over__meta">
            {{ $game->gameTypeLabel() }} · {{ $game->format }} · {{ $game->playModeLabel() }}
            @if ($game->isTally() && $winner) · {{ $game->score($winner) }}–{{ $loser ? $game->score($loser) : 0 }} balls @endif
            @if ($loser) · beat {{ $label($loser) }} @endif
            @if ($streakNow >= 2) · {{ $streakNow }} in a row @endif
        </p>

        @if ($winner && request()->boolean('finished'))
            <div class="tm-stack">
                <a class="tm-btn tm-btn--primary tm-btn--xl"
                   href="{{ route('games.create', array_filter([
                       'a' => $winnerIds,
                       'b' => $nextChallengerIds,
                       'carry_from' => $game->id,
                       'game_type' => $game->game_type,
                       'mode' => $game->play_mode,
                       'balls_to_win' => $game->isTally() ? $game->target_score : null,
                       'format' => $game->format,
                   ])) }}">
                    {{ $nextChallengerIds ? 'Winner stays on · next challenger' : 'Winner stays on' }}
                </a>
                <a class="tm-btn tm-btn--xl" href="{{ route('games.create', ['mode' => $game->play_mode]) }}">New game</a>
                <a class="tm-btn tm-btn--ghost" href="{{ route('queue.index') }}">Queue</a>
            </div>
        @else
            <div class="tm-stack">
                <a class="tm-btn tm-btn--primary tm-btn--xl" href="{{ route('home') }}">Back to the table</a>
                <a class="tm-btn tm-btn--ghost" href="{{ route('games.index') }}">History</a>
            </div>
        @endif

        @if ($canReopen)
            <form method="POST" action="{{ route('games.reopen', $game) }}" class="tm-undo-result" data-guard>
                @csrf
                <button type="submit" class="tm-btn tm-btn--ghost">
                    <span aria-hidden="true">↶</span> Undo result (wrong winner)
                </button>
            </form>
        @endif
    </section>

@else
{{-- ===================== Live table ===================== --}}
    <div class="tm-status">
        <span><span class="tm-dot" aria-hidden="true"></span>{{ $game->gameTypeLabel() }} · {{ $game->format }}@if ($game->table_label) · {{ $game->table_label }}@endif</span>
        <span>{{ $game->playModeLabel() }}</span>
    </div>

    <header class="tm-head">
        <h1>
            @if (! $groupsGame) Nine-ball
            @elseif ($open) Table is open
            @else On the table
            @endif
        </h1>
        @if ($game->isScorekeeper())
            <p>Rack {{ $racks['a'] + $racks['b'] + 1 }} · racks won this match</p>
        @elseif ($game->isTally())
            <p>Race to {{ $game->target_score }} balls</p>
        @elseif ($groupsGame && $open)
            <p>Wait until groups are set, then pick who has solids.</p>
        @endif
    </header>

    <div class="tm-match">
        @foreach (['a', 'b'] as $side)
            @php
                $group = $game->ballGroup($side);
                $kind = $groupsGame ? ($group ?? 'open') : 'nine';
                $crowned = $game->champion_side === $side && $game->win_streak >= 1;
            @endphp
            <section class="tm-card tm-card--{{ $kind }}"
                     aria-label="{{ $label($side) }}: {{ $groupsGame ? $groupName($group) : 'Side '.strtoupper($side) }}">
                @include('partials.ball-glyph', ['kind' => $kind])

                <p class="tm-card__group">{{ $groupsGame ? $groupName($group) : 'Side '.strtoupper($side) }}</p>
                <p class="tm-card__names">
                    @if ($crowned)<span title="{{ $game->win_streak }} straight">👑</span>@endif
                    {{ $label($side) }}
                </p>

                @if ($game->isScorekeeper())
                    <div class="tm-score">
                        <strong>{{ $racks[$side] }}</strong>
                        <small>racks won</small>
                    </div>
                    <button type="button" class="tm-btn tm-btn--primary tm-btn--win" data-open="win-{{ $side }}">
                        + 1 rack win
                    </button>
                @elseif ($game->isTally())
                    <div class="tm-score">
                        <strong>{{ $game->score($side) }}<span class="tm-score__of">/{{ $game->target_score }}</span></strong>
                        <small>balls pocketed</small>
                    </div>
                    <div class="tm-tally">
                        <form method="POST" action="{{ route('games.score', $game) }}" data-guard>
                            @csrf
                            <input type="hidden" name="side" value="{{ $side }}">
                            <input type="hidden" name="delta" value="-1">
                            <button type="submit" class="tm-btn" aria-label="Take a ball back from {{ $label($side) }}"
                                    @disabled($game->score($side) <= 0)>&minus;</button>
                        </form>
                        <form method="POST" action="{{ route('games.score', $game) }}" data-guard>
                            @csrf
                            <input type="hidden" name="side" value="{{ $side }}">
                            <input type="hidden" name="delta" value="1">
                            <input type="hidden" name="group" value="open">
                            <button type="submit" class="tm-btn tm-btn--primary" aria-label="Pocket a ball for {{ $label($side) }}"
                                    @disabled($game->sideHasReachedTarget($side))>+</button>
                        </form>
                    </div>
                @endif
            </section>
        @endforeach
    </div>

    @if ($groupsGame && $open)
        <section class="tm-assign" aria-labelledby="assign-title">
            <h2 id="assign-title">Who has solids?</h2>
            <div class="tm-assign__options">
                @foreach (['a', 'b'] as $side)
                    <form method="POST" action="{{ route('games.groups', $game) }}" data-guard>
                        @csrf
                        <input type="hidden" name="action" value="solids">
                        <input type="hidden" name="side" value="{{ $side }}">
                        <button type="submit" class="tm-btn tm-btn--gold tm-btn--xl">{{ $label($side) }}</button>
                    </form>
                @endforeach
            </div>
            <p>The other side gets stripes automatically.</p>
        </section>
    @endif

    <div class="tm-actions">
        @if ($groupsGame)
            <form method="POST" action="{{ route('games.groups', $game) }}" data-guard>
                @csrf
                <input type="hidden" name="action" value="swap">
                <button type="submit" class="tm-btn" @disabled($open)><span aria-hidden="true">⇄</span> Swap groups</button>
            </form>
        @endif

        <form method="POST" action="{{ route('games.undo', $game) }}" data-guard>
            @csrf
            <button type="submit" class="tm-btn" @disabled(! $game->canUndo())><span aria-hidden="true">↶</span> Undo</button>
        </form>

        @if ($game->isScorekeeper())
            <button type="button" class="tm-btn tm-btn--wide" data-open="rerack"><span aria-hidden="true">↻</span> New rack (no score)</button>
            <button type="button" class="tm-btn tm-btn--ghost tm-btn--wide" data-open="end-match">End match</button>
        @else
            <button type="button" class="tm-btn tm-btn--primary tm-btn--wide tm-btn--xl" data-open="who-won">
                Rack over · who won?
            </button>
            @if ($groupsGame)
                <form method="POST" action="{{ route('games.new-rack', $game) }}" class="tm-btn--wide" data-guard>
                    @csrf
                    <button type="submit" class="tm-btn tm-btn--ghost" @disabled($open)><span aria-hidden="true">↻</span> Re-rack, no result</button>
                </form>
            @endif
        @endif
    </div>

    <details class="tm-more">
        <summary>Table details</summary>
        <form method="POST" action="{{ route('games.update', $game) }}" class="tm-form">
            @csrf
            @method('PATCH')
            <fieldset>
                <legend>Who broke</legend>
                <div class="tm-choices tm-choices--3">
                    @foreach (['none' => 'Not recorded', 'a' => $label('a'), 'b' => $label('b')] as $value => $caption)
                        <label class="tm-choice">
                            <input type="radio" name="break_side" value="{{ $value }}" @checked(($game->break_side ?? 'none') === $value)>
                            <span>{{ $caption }}</span>
                        </label>
                    @endforeach
                </div>
            </fieldset>
            <label class="tm-field">Table
                <input type="text" name="table_label" maxlength="40" value="{{ $game->table_label }}" placeholder="e.g. Garage table">
            </label>
            <label class="tm-field">Notes
                <textarea name="notes" maxlength="2000" rows="3" placeholder="House rules, scratched on the eight…">{{ $game->notes }}</textarea>
            </label>
            <button type="submit" class="tm-btn">Save details</button>
        </form>
        <form method="POST" action="{{ route('games.destroy', $game) }}" class="tm-form" data-confirm="Delete this game and its result?">
            @csrf
            @method('DELETE')
            <button type="submit" class="tm-btn tm-btn--danger">Delete game</button>
        </form>
    </details>

    @if ($otherLiveGames > 0)
        <p class="tm-foot"><a href="{{ route('queue.index') }}">{{ $otherLiveGames }} other {{ $otherLiveGames === 1 ? 'game is' : 'games are' }} on · see the queue</a></p>
    @endif

    {{-- ===================== Dialogs ===================== --}}
    @if ($game->isScorekeeper())
        @foreach (['a', 'b'] as $side)
            <dialog id="win-{{ $side }}" class="tm-dialog" aria-labelledby="win-{{ $side }}-title">
                <form method="POST" action="{{ route('games.rack-win', $game) }}" data-guard>
                    @csrf
                    <input type="hidden" name="side" value="{{ $side }}">
                    <h2 id="win-{{ $side }}-title">{{ $label($side) }} won the rack?</h2>
                    <p>Adds one rack win and opens the table for the next rack. You can undo it.</p>
                    <div class="tm-stack">
                        <button type="submit" class="tm-btn tm-btn--primary tm-btn--xl">Record win</button>
                        <button type="button" class="tm-btn tm-btn--ghost" data-close>Cancel</button>
                    </div>
                </form>
            </dialog>
        @endforeach

        <dialog id="rerack" class="tm-dialog" aria-labelledby="rerack-title">
            <form method="POST" action="{{ route('games.new-rack', $game) }}" data-guard>
                @csrf
                <h2 id="rerack-title">Start a new rack?</h2>
                <p>No rack win is recorded. The ball groups are cleared.</p>
                <div class="tm-stack">
                    <button type="submit" class="tm-btn tm-btn--primary tm-btn--xl">Start rack</button>
                    <button type="button" class="tm-btn tm-btn--ghost" data-close>Cancel</button>
                </div>
            </form>
        </dialog>

        <dialog id="end-match" class="tm-dialog" aria-labelledby="end-title">
            <form method="POST" action="{{ route('games.end-match', $game) }}" data-guard>
                @csrf
                <h2 id="end-title">End the match?</h2>
                <p>Final score {{ $label('a') }} {{ $racks['a'] }}, {{ $label('b') }} {{ $racks['b'] }}. Racks already won stay in history; the rack on the table now is dropped.</p>
                <div class="tm-stack">
                    <button type="submit" class="tm-btn tm-btn--primary tm-btn--xl">End match</button>
                    <button type="button" class="tm-btn tm-btn--ghost" data-close>Keep playing</button>
                </div>
            </form>
        </dialog>
    @else
        <dialog id="who-won" class="tm-dialog" aria-labelledby="who-title">
            <form method="POST" action="{{ route('games.finish', $game) }}" data-guard>
                @csrf
                <h2 id="who-title">Who won this rack?</h2>
                <p>The result is saved to history and the queue moves on.</p>
                <div class="tm-stack">
                    @foreach (['a', 'b'] as $side)
                        <button type="submit" name="winner_side" value="{{ $side }}" class="tm-btn tm-btn--gold tm-btn--xl">{{ $label($side) }}</button>
                    @endforeach
                    <label class="tm-check">
                        <input type="hidden" name="requeue_loser" value="0">
                        <input type="checkbox" name="requeue_loser" value="1" checked>
                        Loser goes back in line
                    </label>
                    <button type="button" class="tm-btn tm-btn--ghost" data-close>Cancel</button>
                </div>
            </form>
        </dialog>
    @endif
@endif
@endsection
