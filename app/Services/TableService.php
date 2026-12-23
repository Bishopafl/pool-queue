<?php

namespace App\Services;

use App\Models\Game;
use Illuminate\Support\Facades\DB;

/**
 * Table Mode actions on a live game: ball groups, new rack, rack wins and undo.
 * Each semantic action pushes one entry on the game's undo stack, so Undo always
 * reverses a whole action, never half of one.
 */
class TableService
{
    public function __construct(private readonly QueueService $queue) {}

    /**
     * "Who has solids?" One answer sets both sides.
     */
    public function assignSolids(Game $game, string $side): void
    {
        $this->changeGroups($game, function (Game $game) use ($side) {
            $game->{'side_'.$side.'_ball_group'} = 'solids';
            $game->{'side_'.Game::otherSide($side).'_ball_group'} = 'stripes';
        });
    }

    public function swapGroups(Game $game): void
    {
        if ($game->tableIsOpen()) {
            return;
        }

        $this->changeGroups($game, function (Game $game) {
            [$game->side_a_ball_group, $game->side_b_ball_group] = [$game->side_b_ball_group, $game->side_a_ball_group];
        });
    }

    /**
     * Re-rack without a result: the table opens again, lineups and score stay.
     */
    public function openTable(Game $game): void
    {
        if ($game->tableIsOpen()) {
            return;
        }

        $this->changeGroups($game, function (Game $game) {
            $game->side_a_ball_group = null;
            $game->side_b_ball_group = null;
        });
    }

    /**
     * Scorekeeper "+1 rack win": close this rack for the winner and rack the next one
     * with the same sides. Safe to call twice: a rack already closed just returns the
     * rack that followed it, so a double tap never records two wins.
     */
    public function recordRackWin(Game $game, string $side): Game
    {
        return DB::transaction(function () use ($game, $side) {
            $game = Game::query()->lockForUpdate()->findOrFail($game->id);

            if (! $game->isLive()) {
                return Game::query()->where('previous_game_id', $game->id)->latest('id')->first() ?? $game;
            }

            $game->forceFill(['side_'.$side.'_score' => 1, 'side_'.Game::otherSide($side).'_score' => 0])->save();
            $this->queue->finishGame(game: $game, winnerSide: $side, requeueLoser: false);

            $next = Game::create([
                'format' => $game->format,
                'game_type' => $game->game_type,
                'play_mode' => 'score',
                'target_score' => $game->target_score,
                'status' => 'in_progress',
                'table_label' => $game->table_label,
                'started_at' => now(),
                'previous_game_id' => $game->id,
                'win_streak' => 0,
                'undo_stack' => [['type' => 'rack_win', 'previous_game_id' => $game->id]],
            ]);

            $next->players()->attach(
                $game->players->mapWithKeys(fn ($player) => [$player->id => ['side' => $player->pivot->side]])->all()
            );

            return $next;
        });
    }

    /**
     * Reverse the last action. Returns the game that should be on screen afterwards
     * (undoing a rack win goes back to the previous rack).
     */
    public function undo(Game $game): Game
    {
        return DB::transaction(function () use ($game) {
            $game = Game::query()->lockForUpdate()->findOrFail($game->id);
            $stack = $game->undo_stack ?? [];
            $last = array_pop($stack);

            if (! $game->isLive() || $last === null) {
                return $game;
            }

            if (($last['type'] ?? null) === 'rack_win') {
                $previous = Game::query()->lockForUpdate()->find($last['previous_game_id'] ?? 0);

                if (! $previous) {
                    $game->forceFill(['undo_stack' => $stack])->save();

                    return $game;
                }

                $game->players()->detach();
                $game->delete();

                $previous->forceFill([
                    'status' => 'in_progress',
                    'winner_side' => null,
                    'completed_at' => null,
                    'side_a_score' => 0,
                    'side_b_score' => 0,
                ])->save();

                return $previous;
            }

            $game->forceFill([
                'side_a_ball_group' => $last['a'] ?? null,
                'side_b_ball_group' => $last['b'] ?? null,
                'undo_stack' => $stack,
            ])->save();

            return $game;
        });
    }

    /**
     * Take back a recorded result ("wrong winner") until the next rack starts:
     * the game goes live again and the loser leaves the queue spot they were given.
     */
    public function reopen(Game $game): bool
    {
        return DB::transaction(function () use ($game) {
            $game = Game::query()->lockForUpdate()->with('players')->findOrFail($game->id);

            if (! $this->canReopen($game)) {
                return false;
            }

            $this->queue->removePlayers($game->sidePlayers(Game::otherSide($game->winner_side))->pluck('id')->all());

            $scores = ['side_a_score' => $game->side_a_score, 'side_b_score' => $game->side_b_score];

            if ($game->isTally()) {
                // The pot that reached the target is taken back, so the rack isn't over again at once.
                $column = 'side_'.$game->winner_side.'_score';
                $scores[$column] = max(0, (int) $game->{$column} - 1);
            } else {
                $scores = ['side_a_score' => 0, 'side_b_score' => 0];
            }

            $game->forceFill($scores + ['status' => 'in_progress', 'winner_side' => null, 'completed_at' => null])->save();

            return true;
        });
    }

    public function canReopen(Game $game): bool
    {
        if (! $game->isCompleted() || ! $game->winner_side) {
            return false;
        }

        if (Game::query()->where('previous_game_id', $game->id)->exists()) {
            return false;
        }

        // Nobody from this game may have started another game since.
        $ids = $game->players->pluck('id')->all();

        return $ids === [] || ! Game::query()->live()
            ->whereHas('players', fn ($query) => $query->whereIn('players.id', $ids))
            ->exists();
    }

    private function changeGroups(Game $game, callable $change): void
    {
        if (! $game->isLive() || ! $game->usesGroups()) {
            return;
        }

        $stack = $game->undo_stack ?? [];
        $stack[] = ['type' => 'groups', 'a' => $game->side_a_ball_group, 'b' => $game->side_b_ball_group];

        $change($game);

        $game->undo_stack = array_slice($stack, -Game::UNDO_LIMIT);
        $game->save();
    }
}
