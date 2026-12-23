@extends('layouts.table')

@section('title', 'Rack a game — Pool Queue')

@section('content')
@php
    $assigned = [];
    foreach ($players as $p) {
        $assigned[$p->id] = in_array($p->id, $preassigned['a'], true) ? 'a' : (in_array($p->id, $preassigned['b'], true) ? 'b' : 'out');
        $assigned[$p->id] = old('assign.'.$p->id, $assigned[$p->id]);
    }
    $mode = old('play_mode', $playMode);
@endphp

<section class="tm-setup">
    <h1>Rack a game</h1>

    <form method="POST" action="{{ route('games.store') }}" id="setup" data-setup data-guard>
        @csrf
        @if ($carryFrom)
            <input type="hidden" name="carry_from" value="{{ $carryFrom }}">
        @endif
        <input type="hidden" name="unnamed" value="0" data-unnamed>

        <fieldset class="tm-field-set">
            <legend>How are you playing?</legend>
            <div class="tm-choices">
                <label class="tm-choice tm-choice--card">
                    <input type="radio" name="play_mode" value="quick" @checked($mode === 'quick')>
                    <span>Quick Play<small>Remember ball groups, pick the winner at the end</small></span>
                </label>
                <label class="tm-choice tm-choice--card">
                    <input type="radio" name="play_mode" value="score" @checked($mode === 'score')>
                    <span>Scorekeeper<small>Count racks won in a match</small></span>
                </label>
            </div>
        </fieldset>

        <fieldset class="tm-field-set">
            <legend>Game</legend>
            <div class="tm-choices">
                @foreach (\App\Models\Game::GAME_TYPES as $value => $meta)
                    <label class="tm-choice">
                        <input type="radio" name="game_type" value="{{ $value }}" data-target="{{ $meta['target'] }}"
                               @checked(old('game_type', $gameType) === $value)>
                        <span>{{ $meta['label'] }}</span>
                    </label>
                @endforeach
            </div>
        </fieldset>

        <fieldset class="tm-field-set">
            <legend>Players</legend>
            <div class="tm-choices tm-choices--3">
                @foreach (['1v1' => 'Singles', '2v1' => '2 on 1', '2v2' => 'Doubles'] as $value => $caption)
                    <label class="tm-choice">
                        <input type="radio" name="format" value="{{ $value }}" @checked(old('format', $formatChoice) === $value)>
                        <span>{{ $caption }}</span>
                    </label>
                @endforeach
            </div>
        </fieldset>

        <fieldset class="tm-field-set">
            <legend>Choose sides</legend>

            @if ($players->isEmpty())
                <p class="tm-hint">No players yet. Add one below, or start without names.</p>
            @else
                <div class="tm-slots">
                    @foreach (['a', 'b'] as $side)
                        <button type="button" class="tm-slot" data-slot="{{ $side }}" aria-pressed="{{ $side === 'a' ? 'true' : 'false' }}">
                            <strong>Side {{ strtoupper($side) }}</strong>
                            <span class="tm-slot__names" data-slot-names="{{ $side }}">Choose players</span>
                        </button>
                    @endforeach
                </div>
                <p class="tm-hint" data-lineup-hint aria-live="polite">Tap a side, then tap players. Tap a name again to remove it.</p>

                @if ($lastLineup)
                    <button type="button" class="tm-btn tm-btn--ghost tm-btn--sm" data-repeat
                            data-a="{{ implode(',', $lastLineup['a']) }}" data-b="{{ implode(',', $lastLineup['b']) }}"
                            data-format="{{ $lastLineup['format'] }}">Repeat last lineup</button>
                @endif

                <div class="tm-roster">
                    @foreach ($players as $player)
                        <button type="button" class="tm-btn tm-roster__p" data-player="{{ $player->id }}" data-name="{{ $player->short_name }}">
                            {{ $player->short_name }}<span class="tm-roster__tag" data-tag></span>
                        </button>
                        <input type="hidden" name="assign[{{ $player->id }}]" value="{{ $assigned[$player->id] }}" data-assign="{{ $player->id }}">
                    @endforeach
                </div>
            @endif
        </fieldset>

        <details class="tm-more" @if ($mode === 'tally' || $errors->has('balls_to_win')) open @endif>
            <summary>Advanced</summary>
            <label class="tm-choice tm-choice--card">
                <input type="radio" name="play_mode" value="tally" @checked($mode === 'tally')>
                <span>Ball tally<small>Count balls pocketed; first to the target wins the rack (the original mode)</small></span>
            </label>
            <label class="tm-field">Balls to win (ball tally only)
                <input type="number" name="balls_to_win" min="1" max="15" inputmode="numeric" value="{{ old('balls_to_win', $ballsToWin) }}" data-balls>
            </label>
            <fieldset class="tm-field-set">
                <legend>Who breaks</legend>
                <div class="tm-choices tm-choices--3">
                    @foreach (['none' => 'At the table', 'a' => 'Side A', 'b' => 'Side B'] as $value => $caption)
                        <label class="tm-choice">
                            <input type="radio" name="break_side" value="{{ $value }}" @checked(old('break_side', 'none') === $value)>
                            <span>{{ $caption }}</span>
                        </label>
                    @endforeach
                </div>
            </fieldset>
            <label class="tm-field">Table (optional)
                <input type="text" name="table_label" maxlength="40" value="{{ old('table_label') }}" placeholder="e.g. Garage table">
            </label>
        </details>

        <div class="tm-setup__foot">
            <button type="submit" class="tm-btn tm-btn--primary tm-btn--xl" data-start>Start game</button>
        </div>
        <div class="tm-stack">
            <button type="submit" class="tm-btn tm-btn--ghost" data-start-unnamed>Start without player names</button>
            <a class="tm-btn tm-btn--ghost" href="{{ route('home') }}">Cancel</a>
        </div>
    </form>

    <form method="POST" action="{{ route('players.store') }}" class="tm-newplayer" data-guard>
        @csrf
        <label class="tm-field">New player or guest
            <input type="text" name="name" maxlength="80" required autocomplete="off" placeholder="Name">
        </label>
        <button type="submit" class="tm-btn">Add player</button>
    </form>
</section>
@endsection
