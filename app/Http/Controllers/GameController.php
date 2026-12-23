<?php

namespace App\Http\Controllers;

use App\Models\Game;
use App\Models\Player;
use App\Models\QueueEntry;
use App\Services\GameScoringService;
use App\Services\QueueService;
use App\Services\TableService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class GameController extends Controller
{
    public function __construct(
        private readonly QueueService $queue,
        private readonly GameScoringService $scoring,
        private readonly TableService $table,
    ) {}

    public function index(Request $request): View
    {
        $games = Game::query()
            ->whereIn('status', ['completed', 'abandoned'])
            ->with('players')
            ->when($request->string('format')->toString(), fn ($query, $format) => $query->where('format', $format))
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        return view('games.index', [
            'games' => $games,
            'format' => $request->string('format')->toString(),
        ]);
    }

    public function create(Request $request): View
    {
        $gameType = $request->query('game_type');
        $gameType = array_key_exists($gameType, Game::GAME_TYPES) ? $gameType : 'eight_ball';

        $ballsToWin = (int) $request->query('balls_to_win');
        if ($ballsToWin < 1 || $ballsToWin > 15) {
            $ballsToWin = Game::defaultTargetFor($gameType);
        }

        $format = $request->query('format');
        $mode = $request->query('mode');

        // Recently played first, so tonight's regulars sit at the top of the roster.
        $players = Player::active()
            ->withMax('games as last_played_at', 'games.started_at')
            ->get()
            ->sortBy([['last_played_at', 'desc'], ['name', 'asc']])
            ->values();

        $last = Game::query()->whereIn('status', ['completed', 'in_progress'])->has('players')
            ->with('players')->latest('id')->first();

        return view('games.create', [
            'players' => $players,
            'playMode' => array_key_exists((string) $mode, Game::PLAY_MODES) ? $mode : 'quick',
            'lastLineup' => $last ? [
                'a' => $last->sidePlayers('a')->pluck('id')->all(),
                'b' => $last->sidePlayers('b')->pluck('id')->all(),
                'format' => $last->format,
            ] : null,
            'preassigned' => [
                'a' => $this->parseIdList($request->query('a')),
                'b' => $this->parseIdList($request->query('b')),
            ],
            'gameType' => $gameType,
            'ballsToWin' => $ballsToWin,
            'formatChoice' => in_array($format, ['1v1', '2v1', '2v2'], true) ? $format : '1v1',
            'carryFrom' => $this->parseIdList($request->query('carry_from'))[0] ?? null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'format' => ['required', 'in:1v1,2v1,2v2'],
            'game_type' => ['required', 'in:'.implode(',', array_keys(Game::GAME_TYPES))],
            'play_mode' => ['nullable', 'in:'.implode(',', array_keys(Game::PLAY_MODES))],
            'unnamed' => ['nullable', 'boolean'],
            'balls_to_win' => ['nullable', 'integer', 'between:1,15'],
            'carry_from' => ['nullable', 'integer', 'exists:games,id'],
            'table_label' => ['nullable', 'string', 'max:40'],
            'break_side' => ['nullable', 'in:a,b,none'],
            'assign' => ['nullable', 'array'],
            'assign.*' => ['nullable', 'in:a,b,out'],
        ]);

        $sideA = [];
        $sideB = [];

        $playMode = $data['play_mode'] ?? 'tally';
        $unnamed = $playMode === 'quick' && $request->boolean('unnamed');

        foreach ($unnamed ? [] : ($data['assign'] ?? []) as $playerId => $side) {
            if ($side === 'a') {
                $sideA[] = (int) $playerId;
            } elseif ($side === 'b') {
                $sideB[] = (int) $playerId;
            }
        }

        if (! $unnamed) {
            $this->assertLineupMatchesFormat($data['format'], $sideA, $sideB);
            $this->assertPlayersAreFree(array_merge($sideA, $sideB));
        }

        $target = $playMode === 'tally'
            ? (int) ($data['balls_to_win'] ?? Game::defaultTargetFor($data['game_type']))
            : Game::defaultTargetFor($data['game_type']);

        $carry = $this->resolveCarry($data['carry_from'] ?? null, $sideA, $sideB);

        $breakSide = $this->normalizeSide($data['break_side'] ?? null);

        $game = DB::transaction(function () use ($data, $sideA, $sideB, $carry, $breakSide, $playMode, $target) {
            $game = Game::create([
                'format' => $data['format'],
                'game_type' => $data['game_type'],
                'play_mode' => $playMode,
                'target_score' => $target,
                'status' => 'in_progress',
                'table_label' => $data['table_label'] ?? null,
                'break_side' => $breakSide,
                'shooting_side' => $breakSide, // the breaker is up first
                'started_at' => now(),
                'previous_game_id' => $carry['previous_game_id'],
                'champion_side' => $carry['champion_side'],
                'win_streak' => $carry['win_streak'],
            ]);

            $attach = [];

            foreach ($sideA as $id) {
                $attach[$id] = ['side' => 'a'];
            }

            foreach ($sideB as $id) {
                $attach[$id] = ['side' => 'b'];
            }

            if ($attach !== []) {
                $game->players()->attach($attach);
            }

            // Anyone racking up is no longer waiting.
            $this->queue->removePlayers(array_merge($sideA, $sideB));

            return $game;
        });

        return redirect()
            ->route('games.show', $game)
            ->with('status', 'Game on. The table is open.');
    }

    public function show(Request $request, Game $game): View
    {
        $game->load('players', 'previousGame');

        // Who the modal's "winner stays on" button lines up as the next challenger.
        $nextChallengerIds = '';

        if ($request->boolean('finished') && $game->isCompleted() && $game->winner_side) {
            $winnerIds = $game->sidePlayers($game->winner_side)->pluck('id')->all();

            $next = QueueEntry::ordered()->with('players')->get()
                ->first(fn (QueueEntry $entry) => $entry->players->isNotEmpty()
                    && $entry->players->pluck('id')->intersect($winnerIds)->isEmpty());

            $nextChallengerIds = $next ? $next->players->pluck('id')->join(',') : '';
        }

        return view('games.show', [
            'game' => $game,
            'nextChallengerIds' => $nextChallengerIds,
            'canReopen' => $game->isCompleted() && $this->table->canReopen($game),
            'racks' => ['a' => $game->racksWon('a'), 'b' => $game->racksWon('b')],
            'otherLiveGames' => Game::live()->whereKeyNot($game->id)->count(),
        ]);
    }

    /**
     * Table details: who broke, which group each side is shooting, notes.
     */
    public function update(Request $request, Game $game): RedirectResponse
    {
        $data = $request->validate([
            'table_label' => ['nullable', 'string', 'max:40'],
            'break_side' => ['nullable', 'in:a,b,none'],
            'ball_group_side' => ['nullable', 'in:a,b'],
            'ball_group' => ['nullable', 'in:stripes,solids,open'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if ($request->has('table_label')) {
            $game->table_label = $data['table_label'] ?? null;
        }

        if ($request->has('break_side')) {
            $game->break_side = $this->normalizeSide($data['break_side'] ?? null);
        }

        if ($request->has('notes')) {
            $game->notes = $data['notes'] ?? null;
        }

        // Assigning a group to one side always assigns the complement to the other.
        if (! empty($data['ball_group_side']) && ! empty($data['ball_group'])) {
            $side = $data['ball_group_side'];
            $group = $data['ball_group'] === 'open' ? null : $data['ball_group'];

            $game->{'side_'.$side.'_ball_group'} = $group;
            $game->{'side_'.Game::otherSide($side).'_ball_group'} = Game::otherBallGroup($group);

            // Calling a real group means that side is the one shooting it.
            if ($group !== null) {
                $game->shooting_side = $side;
            }
        }

        $game->save();

        return back()->with('status', 'Table updated.');
    }

    /**
     * Hand the table to a side. The app can't see a missed shot, so the
     * operator taps the other player when the turn changes.
     */
    public function turn(Request $request, Game $game): RedirectResponse
    {
        $data = $request->validate(['side' => ['required', 'in:a,b']]);

        $this->scoring->passTurn($game, $data['side']);

        return back();
    }

    /**
     * Bump a side's pocketed-ball count. The first pot on an open table detours
     * through the "which group?" popup; hitting the target ends the rack.
     */
    public function score(Request $request, Game $game): RedirectResponse
    {
        $data = $request->validate([
            'side' => ['required', 'in:a,b'],
            'delta' => ['required', 'integer', 'between:-1,1'],
            'group' => ['nullable', 'in:stripes,solids,open'],
        ]);

        if (! $game->isLive()) {
            return back();
        }

        $side = $data['side'];
        $delta = (int) $data['delta'];
        $answeredGroup = $request->filled('group');

        // First pot while the table is open: stop and ask which group went down.
        if ($delta > 0 && $game->tableIsOpen() && ! $answeredGroup) {
            return redirect()->route('games.show', [$game, 'call_group' => $side]);
        }

        // A group answered from the popup is set (with its complement) as the pot is counted.
        $finished = $this->scoring->addPot($game, $side, $delta, $answeredGroup ? $data['group'] : null);

        if ($finished) {
            return redirect()->route('games.show', [$game, 'finished' => 1]);
        }

        return $answeredGroup
            ? redirect()->route('games.show', $game)
            : back();
    }

    /**
     * Call the game manually (early 8-ball, scratch on the 8, conceded rack).
     * Ends on the same "game over" screen as an auto-finish.
     */
    public function finish(Request $request, Game $game): RedirectResponse
    {
        $data = $request->validate([
            'winner_side' => ['required', 'in:a,b'],
            'requeue_loser' => ['nullable', 'boolean'],
        ]);

        if ($game->isCompleted()) {
            return redirect()->route('games.show', [$game, 'finished' => 1]);
        }

        $winnerSide = $data['winner_side'];

        // A called game with no ball count recorded still shows a 1-0 line.
        if ($game->side_a_score === 0 && $game->side_b_score === 0) {
            $game->forceFill(['side_'.$winnerSide.'_score' => 1])->save();
        }

        $this->queue->finishGame(
            game: $game,
            winnerSide: $winnerSide,
            requeueLoser: (bool) ($data['requeue_loser'] ?? true),
        );

        return redirect()->route('games.show', [$game, 'finished' => 1]);
    }

    public function destroy(Game $game): RedirectResponse
    {
        $game->players()->detach();
        $game->delete();

        return redirect()->route('queue.index')->with('status', 'Game deleted.');
    }

    /**
     * 2v1 may be racked either way round, so counts are compared unordered.
     *
     * @param  array<int, int>  $sideA
     * @param  array<int, int>  $sideB
     */
    private function assertLineupMatchesFormat(string $format, array $sideA, array $sideB): void
    {
        $expected = Game::FORMATS[$format];
        $actual = [count($sideA), count($sideB)];

        sort($expected);
        sort($actual);

        if ($expected !== $actual) {
            throw ValidationException::withMessages([
                'assign' => sprintf(
                    'A %s game needs %d and %d players. You picked %d and %d.',
                    $format,
                    Game::FORMATS[$format][0],
                    Game::FORMATS[$format][1],
                    count($sideA),
                    count($sideB),
                ),
            ]);
        }
    }

    /**
     * @param  array<int, int>  $playerIds
     */
    private function assertPlayersAreFree(array $playerIds): void
    {
        $known = Player::query()->whereIn('id', $playerIds)->pluck('id');

        if ($known->count() !== count($playerIds)) {
            throw ValidationException::withMessages([
                'assign' => 'One of the players in that lineup no longer exists. Reload and try again.',
            ]);
        }

        $busy = Player::query()
            ->whereIn('players.id', $playerIds)
            ->whereHas('games', fn ($query) => $query->where('games.status', 'in_progress'))
            ->pluck('name');

        if ($busy->isNotEmpty()) {
            throw ValidationException::withMessages([
                'assign' => $busy->join(', ').' '.($busy->count() === 1 ? 'is' : 'are').' already in a live game.',
            ]);
        }
    }

    private function normalizeSide(?string $side): ?string
    {
        return in_array($side, ['a', 'b'], true) ? $side : null;
    }

    /**
     * Work out whether this new game continues a winner-stays streak, and on
     * which side the crown now sits.
     *
     * @param  array<int, int>  $sideA
     * @param  array<int, int>  $sideB
     * @return array{previous_game_id: int|null, champion_side: string|null, win_streak: int}
     */
    private function resolveCarry(?int $carryFrom, array $sideA, array $sideB): array
    {
        $none = ['previous_game_id' => null, 'champion_side' => null, 'win_streak' => 0];

        if (! $carryFrom) {
            return $none;
        }

        $previous = Game::with('players')->find($carryFrom);

        if (! $previous || ! $previous->isCompleted() || ! $previous->winner_side) {
            return $none;
        }

        $championIds = $previous->sidePlayers($previous->winner_side)->pluck('id')->all();

        if ($championIds === []) {
            return $none;
        }

        $championSide = match (true) {
            array_diff($championIds, $sideA) === [] => 'a',
            array_diff($championIds, $sideB) === [] => 'b',
            default => null,
        };

        if ($championSide === null) {
            return $none;
        }

        return [
            'previous_game_id' => $previous->id,
            'champion_side' => $championSide,
            'win_streak' => $previous->championDefended() ? (int) $previous->win_streak + 1 : 1,
        ];
    }

    /**
     * @return array<int, int>
     */
    private function parseIdList(?string $value): array
    {
        if (! $value) {
            return [];
        }

        return array_values(array_filter(array_map('intval', explode(',', $value))));
    }
}
