<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Game extends Model
{
    /**
     * Player counts per side, keyed by format. For 2v1 either side may hold
     * the pair, so counts are compared as an unordered pair.
     */
    public const FORMATS = [
        '1v1' => [1, 1],
        '2v1' => [2, 1],
        '2v2' => [2, 2],
    ];

    /**
     * Rulesets, with the default number of balls a side pockets to win the rack.
     */
    public const GAME_TYPES = [
        'eight_ball' => ['label' => 'Eight-ball', 'target' => 8],
        'nine_ball' => ['label' => 'Nine-ball', 'target' => 9],
    ];

    /**
     * How a game is played. quick = remember ball groups, record only who won;
     * score = racks won in a match between the same two sides;
     * tally = count pocketed balls up to target_score (the original mode).
     */
    public const PLAY_MODES = [
        'quick' => 'Quick Play',
        'score' => 'Scorekeeper',
        'tally' => 'Ball tally',
    ];

    public const UNDO_LIMIT = 20;

    protected $fillable = [
        'format',
        'game_type',
        'play_mode',
        'target_score',
        'status',
        'table_label',
        'break_side',
        'shooting_side',
        'side_a_ball_group',
        'side_b_ball_group',
        'side_a_score',
        'side_b_score',
        'winner_side',
        'win_streak',
        'champion_side',
        'previous_game_id',
        'notes',
        'undo_stack',
        'started_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'side_a_score' => 'integer',
            'side_b_score' => 'integer',
            'target_score' => 'integer',
            'win_streak' => 'integer',
            'undo_stack' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * Default balls-to-win for a ruleset.
     */
    public static function defaultTargetFor(string $gameType): int
    {
        return self::GAME_TYPES[$gameType]['target'] ?? 8;
    }

    public function playModeLabel(): string
    {
        return self::PLAY_MODES[$this->play_mode] ?? 'Ball tally';
    }

    public function isQuick(): bool
    {
        return $this->play_mode === 'quick';
    }

    public function isScorekeeper(): bool
    {
        return $this->play_mode === 'score';
    }

    public function isTally(): bool
    {
        return ! in_array($this->play_mode, ['quick', 'score'], true);
    }

    /**
     * Solids and stripes only exist in eight-ball.
     */
    public function usesGroups(): bool
    {
        return $this->game_type === 'eight_ball';
    }

    public function canUndo(): bool
    {
        return ! empty($this->undo_stack);
    }

    /**
     * Player ids per side, sorted, for comparing lineups between racks.
     *
     * @return array{a: array<int, int>, b: array<int, int>}
     */
    public function lineup(): array
    {
        $ids = fn (string $side) => $this->sidePlayers($side)->pluck('id')->sort()->values()->all();

        return ['a' => $ids('a'), 'b' => $ids('b')];
    }

    /**
     * Scorekeeper: racks this side has won earlier in the same match (same lineup,
     * chained through previous_game_id), not counting the rack on the table.
     */
    public function racksWon(string $side): int
    {
        if (! $this->isScorekeeper()) {
            return 0;
        }

        $lineup = $this->lineup();
        $wins = 0;
        $game = $this->previousGame;

        for ($i = 0; $game && $i < 500; $i++) {
            $game->loadMissing('players');

            if (! $game->isScorekeeper() || $game->lineup() !== $lineup) {
                break;
            }

            if ($game->winner_side === $side) {
                $wins++;
            }

            $game = $game->previousGame;
        }

        return $wins;
    }

    public function gameTypeLabel(): string
    {
        return self::GAME_TYPES[$this->game_type]['label'] ?? ucfirst((string) $this->game_type);
    }

    /**
     * Has this side pocketed enough balls to have won the rack?
     */
    public function sideHasReachedTarget(string $side): bool
    {
        return $this->score($side) >= (int) $this->target_score;
    }

    /**
     * No group called yet — the next pot decides stripes vs solids.
     */
    public function tableIsOpen(): bool
    {
        return $this->side_a_ball_group === null && $this->side_b_ball_group === null;
    }

    public function isShooting(string $side): bool
    {
        return $this->shooting_side === $side;
    }

    /**
     * True while a winner-stays streak is running on this game.
     */
    public function hasCrown(): bool
    {
        return $this->champion_side !== null && (int) $this->win_streak >= 1;
    }

    /**
     * Does the crowned side still hold it after this game's result?
     */
    public function championDefended(): bool
    {
        return $this->champion_side !== null && $this->champion_side === $this->winner_side;
    }

    public function previousGame(): BelongsTo
    {
        return $this->belongsTo(Game::class, 'previous_game_id');
    }

    public function participations(): HasMany
    {
        return $this->hasMany(GamePlayer::class);
    }

    public function players(): BelongsToMany
    {
        return $this->belongsToMany(Player::class, 'game_players')
            ->withPivot('side')
            ->withTimestamps();
    }

    /**
     * Players on one side of the table. Expects the players relation to be loaded.
     */
    public function sidePlayers(string $side): Collection
    {
        return $this->players
            ->filter(fn (Player $player) => $player->pivot->side === $side)
            ->values();
    }

    public function ballGroup(string $side): ?string
    {
        return $side === 'a' ? $this->side_a_ball_group : $this->side_b_ball_group;
    }

    public function score(string $side): int
    {
        return (int) ($side === 'a' ? $this->side_a_score : $this->side_b_score);
    }

    public function sideLabel(string $side): string
    {
        $players = $this->sidePlayers($side);

        return $players->isEmpty()
            ? 'Side ' . strtoupper($side)
            : $players->pluck('short_name')->join(' & ');
    }

    public function loserSide(): ?string
    {
        if ($this->winner_side === null) {
            return null;
        }

        return $this->winner_side === 'a' ? 'b' : 'a';
    }

    public function isLive(): bool
    {
        return $this->status === 'in_progress';
    }

    public function isCompleted(): bool
    {
        return $this->status === 'completed';
    }

    public static function otherSide(string $side): string
    {
        return $side === 'a' ? 'b' : 'a';
    }

    public static function otherBallGroup(?string $group): ?string
    {
        return match ($group) {
            'stripes' => 'solids',
            'solids' => 'stripes',
            default => null,
        };
    }

    public function scopeLive(Builder $query): Builder
    {
        return $query->where('status', 'in_progress');
    }

    public function scopeCompleted(Builder $query): Builder
    {
        return $query->where('status', 'completed');
    }
}
