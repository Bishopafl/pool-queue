<?php

namespace Tests\Feature;

use App\Models\Game;
use App\Models\Player;
use App\Models\QueueEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Table Mode (documentation/pool-queue/pool-queue-ux-brief.md + implementation-decisions.md):
 * Quick Play, Scorekeeper, ball tally, groups, undo, and the setup screen.
 */
class TableModeTest extends TestCase
{
    use RefreshDatabase;

    private function player(string $name): Player
    {
        return Player::create(['name' => $name, 'is_active' => true, 'side_a_color' => '#f0c14b', 'side_b_color' => '#2d63a8']);
    }

    /**
     * A live game with one player a side (or none, for an unnamed game).
     */
    private function game(string $mode = 'quick', array $attributes = [], bool $named = true): Game
    {
        $game = Game::create($attributes + [
            'format' => '1v1',
            'game_type' => 'eight_ball',
            'play_mode' => $mode,
            'target_score' => 8,
            'status' => 'in_progress',
            'started_at' => now(),
        ]);

        if ($named) {
            $game->players()->attach([
                $this->player('Adam')->id => ['side' => 'a'],
                $this->player('Victor')->id => ['side' => 'b'],
            ]);
        }

        return $game;
    }

    public function test_home_opens_the_only_live_game_and_otherwise_the_queue(): void
    {
        $this->get('/')->assertRedirect(route('queue.index'));

        $game = $this->game();
        $this->get('/')->assertRedirect(route('games.show', $game));

        $this->game('quick', [], false);
        $this->get('/')->assertRedirect(route('queue.index'));
    }

    public function test_live_table_shows_both_groups_and_names(): void
    {
        $game = $this->game('quick', ['side_a_ball_group' => 'solids', 'side_b_ball_group' => 'stripes']);

        $this->get(route('games.show', $game))->assertOk()
            ->assertSeeInOrder(['Solids', 'Adam', 'Stripes', 'Victor'])
            ->assertDontSee('Who has solids?');
    }

    public function test_open_table_asks_who_has_solids(): void
    {
        $this->get(route('games.show', $this->game()))->assertOk()
            ->assertSee('Table is open')->assertSee('Who has solids?');
    }

    public function test_choosing_solids_gives_the_other_side_stripes(): void
    {
        $game = $this->game();

        $this->post(route('games.groups', $game), ['action' => 'solids', 'side' => 'b'])
            ->assertRedirect(route('games.show', $game));

        $game->refresh();
        $this->assertSame(['stripes', 'solids'], [$game->side_a_ball_group, $game->side_b_ball_group]);
    }

    public function test_swap_exchanges_groups_and_undo_restores_each_step(): void
    {
        $game = $this->game();

        $this->post(route('games.groups', $game), ['action' => 'solids', 'side' => 'a']);
        $this->post(route('games.groups', $game), ['action' => 'swap']);
        $this->assertSame(['stripes', 'solids'], [$game->refresh()->side_a_ball_group, $game->side_b_ball_group]);

        $this->post(route('games.undo', $game));
        $this->assertSame(['solids', 'stripes'], [$game->refresh()->side_a_ball_group, $game->side_b_ball_group]);

        $this->post(route('games.undo', $game));
        $this->assertTrue($game->refresh()->tableIsOpen());
        $this->assertFalse($game->canUndo());
    }

    public function test_new_rack_opens_the_table_without_touching_lineup_or_score(): void
    {
        $game = $this->game('score', ['side_a_ball_group' => 'solids', 'side_b_ball_group' => 'stripes']);

        $this->post(route('games.new-rack', $game));

        $game->refresh()->load('players');
        $this->assertTrue($game->tableIsOpen());
        $this->assertSame('in_progress', $game->status);
        $this->assertSame([0, 0], [$game->side_a_score, $game->side_b_score]);
        $this->assertCount(2, $game->players);

        $this->post(route('games.undo', $game));
        $this->assertSame('solids', $game->refresh()->side_a_ball_group);
    }

    public function test_quick_play_who_won_records_one_result_and_requeues_the_loser(): void
    {
        $game = $this->game('quick', ['side_a_ball_group' => 'solids', 'side_b_ball_group' => 'stripes']);

        $this->post(route('games.finish', $game), ['winner_side' => 'a', 'requeue_loser' => 1])
            ->assertRedirect(route('games.show', [$game, 'finished' => 1]));
        // A second tap on the same dialog changes nothing.
        $this->post(route('games.finish', $game), ['winner_side' => 'b', 'requeue_loser' => 1]);

        $game->refresh();
        $this->assertSame(['completed', 'a', 1, 0], [$game->status, $game->winner_side, $game->side_a_score, $game->side_b_score]);
        $this->assertSame(1, QueueEntry::count());

        $this->get(route('games.show', [$game, 'finished' => 1]))->assertOk()
            ->assertSee('Adam won')->assertSee('Winner stays on')->assertSee('Undo result');
    }

    public function test_undo_result_puts_the_game_back_until_the_next_rack_starts(): void
    {
        $game = $this->game('quick');
        $this->post(route('games.finish', $game), ['winner_side' => 'b', 'requeue_loser' => 1]);

        $this->post(route('games.reopen', $game))->assertRedirect(route('games.show', $game));

        $game->refresh();
        $this->assertSame(['in_progress', null, 0, 0], [$game->status, $game->winner_side, $game->side_a_score, $game->side_b_score]);
        $this->assertSame(0, QueueEntry::count(), 'the loser leaves the queue again');

        // Finish again, then start the next rack from it: the result is locked in.
        $this->post(route('games.finish', $game), ['winner_side' => 'b', 'requeue_loser' => 0]);
        Game::create(['format' => '1v1', 'game_type' => 'eight_ball', 'play_mode' => 'quick', 'target_score' => 8,
            'status' => 'in_progress', 'started_at' => now(), 'previous_game_id' => $game->id]);

        $this->post(route('games.reopen', $game));
        $this->assertSame('completed', $game->refresh()->status);
    }

    public function test_scorekeeper_rack_win_counts_and_racks_the_next_rack_with_the_same_sides(): void
    {
        $game = $this->game('score', ['side_a_ball_group' => 'solids', 'side_b_ball_group' => 'stripes']);

        $this->post(route('games.rack-win', $game), ['side' => 'b']);

        $next = Game::query()->where('previous_game_id', $game->id)->firstOrFail();
        $this->assertSame(['completed', 'b'], [$game->refresh()->status, $game->winner_side]);
        $this->assertSame(['in_progress', 'score'], [$next->status, $next->play_mode]);
        $this->assertTrue($next->tableIsOpen());
        $this->assertSame($game->load('players')->lineup(), $next->load('players')->lineup());
        $this->assertSame([0, 1], [$next->racksWon('a'), $next->racksWon('b')]);
        $this->assertSame(0, QueueEntry::count(), 'a match keeps both sides at the table');

        $this->post(route('games.rack-win', $next), ['side' => 'b']);
        $third = Game::query()->where('previous_game_id', $next->id)->firstOrFail();
        $this->get(route('games.show', $third))->assertOk()->assertSee('Rack 3');
        $this->assertSame([0, 2], [$third->racksWon('a'), $third->racksWon('b')]);
    }

    public function test_a_double_tapped_rack_win_is_recorded_once(): void
    {
        $game = $this->game('score');

        $this->post(route('games.rack-win', $game), ['side' => 'a']);
        $next = Game::query()->where('previous_game_id', $game->id)->firstOrFail();

        $this->post(route('games.rack-win', $game), ['side' => 'a'])
            ->assertRedirect(route('games.show', $next));

        $this->assertSame(2, Game::count());
        $this->assertSame(1, $next->racksWon('a'));
    }

    public function test_undoing_a_rack_win_goes_back_to_the_previous_rack(): void
    {
        $game = $this->game('score', ['side_a_ball_group' => 'solids', 'side_b_ball_group' => 'stripes']);
        $this->post(route('games.rack-win', $game), ['side' => 'a']);
        $next = Game::query()->where('previous_game_id', $game->id)->firstOrFail();

        $this->post(route('games.undo', $next))->assertRedirect(route('games.show', $game));

        $this->assertNull(Game::find($next->id));
        $game->refresh();
        $this->assertSame(['in_progress', null, 'solids'], [$game->status, $game->winner_side, $game->side_a_ball_group]);
    }

    public function test_end_match_drops_only_the_unplayed_rack(): void
    {
        $game = $this->game('score');
        $this->post(route('games.rack-win', $game), ['side' => 'a']);
        $next = Game::query()->where('previous_game_id', $game->id)->firstOrFail();

        $this->post(route('games.end-match', $next))->assertRedirect(route('queue.index'))
            ->assertSessionHas('status', 'Match over: Adam 1, Victor 0.');

        $this->assertNull(Game::find($next->id));
        $this->assertSame('completed', $game->refresh()->status);
    }

    public function test_nine_ball_has_no_group_selector_and_ignores_group_posts(): void
    {
        $game = $this->game('quick', ['game_type' => 'nine_ball']);

        $this->get(route('games.show', $game))->assertOk()
            ->assertDontSee('Who has solids?')->assertDontSee('Swap groups');

        $this->post(route('games.groups', $game), ['action' => 'solids', 'side' => 'a']);
        $this->assertTrue($game->refresh()->tableIsOpen());
    }

    public function test_ball_tally_keeps_the_ball_count_and_target(): void
    {
        $game = $this->game('tally');

        $this->get(route('games.show', $game))->assertOk()->assertSee('Race to 8 balls')->assertSee('balls pocketed');

        // The tally "+" on an open table counts the ball without the old group popup.
        $this->post(route('games.score', $game), ['side' => 'a', 'delta' => 1, 'group' => 'open'])
            ->assertRedirect(route('games.show', $game));
        $this->assertSame(1, $game->refresh()->side_a_score);
    }

    public function test_games_from_before_table_mode_read_as_ball_tally(): void
    {
        $game = Game::create(['format' => '1v1', 'game_type' => 'eight_ball', 'target_score' => 8,
            'status' => 'completed', 'winner_side' => 'a', 'side_a_score' => 8, 'side_b_score' => 5, 'started_at' => now()]);

        $this->assertSame('tally', $game->refresh()->play_mode);
        $this->assertTrue($game->isTally());
    }

    public function test_setup_starts_a_quick_play_game_from_the_roster(): void
    {
        $a = $this->player('Diamond');
        $b = $this->player('Eileen');

        $this->get(route('games.create'))->assertOk()->assertSee('Rack a game')->assertSee('Quick Play');

        $response = $this->post(route('games.store'), [
            'format' => '1v1', 'game_type' => 'eight_ball', 'play_mode' => 'quick',
            'assign' => [$a->id => 'a', $b->id => 'b'],
        ]);

        $game = Game::query()->latest('id')->firstOrFail();
        $response->assertRedirect(route('games.show', $game));
        $this->assertSame(['quick', 8], [$game->play_mode, $game->target_score]);
    }

    public function test_setup_enforces_side_sizes_and_unique_players(): void
    {
        $a = $this->player('Diamond');
        $b = $this->player('Eileen');
        $c = $this->player('Mikayla');

        // 2v1 either way round is fine.
        $this->post(route('games.store'), ['format' => '2v1', 'game_type' => 'eight_ball', 'play_mode' => 'score',
            'assign' => [$a->id => 'a', $b->id => 'b', $c->id => 'b']])->assertSessionHasNoErrors();

        // Those three are now busy, and 1v1 with three players is refused.
        $d = $this->player('Poppin P');
        $this->post(route('games.store'), ['format' => '1v1', 'game_type' => 'eight_ball', 'play_mode' => 'quick',
            'assign' => [$a->id => 'a', $d->id => 'b']])->assertSessionHasErrors('assign');
        $this->assertSame(1, Game::count());
    }

    public function test_unnamed_quick_play_needs_no_players(): void
    {
        $this->post(route('games.store'), ['format' => '2v2', 'game_type' => 'eight_ball', 'play_mode' => 'quick', 'unnamed' => 1]);

        $game = Game::query()->latest('id')->firstOrFail();
        $this->assertCount(0, $game->players);
        $this->get(route('games.show', $game))->assertOk()->assertSee('Side A')->assertSee('Side B');

        $this->post(route('games.finish', $game), ['winner_side' => 'a', 'requeue_loser' => 1]);
        $this->assertSame('completed', $game->refresh()->status);
        $this->assertSame(0, QueueEntry::count());
    }

    public function test_unnamed_is_refused_outside_quick_play(): void
    {
        $this->post(route('games.store'), ['format' => '1v1', 'game_type' => 'eight_ball', 'play_mode' => 'score', 'unnamed' => 1])
            ->assertSessionHasErrors('assign');
    }
}
