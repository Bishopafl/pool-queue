<?php

namespace App\Http\Controllers;

use App\Models\Game;
use App\Services\TableService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Table Mode buttons on the live screen. Every action redirects back to the
 * live table, so a refresh never repeats it.
 */
class TableController extends Controller
{
    public function __construct(private readonly TableService $table) {}

    /**
     * Home: straight to the table when exactly one game is on, else the queue.
     */
    public function home(): RedirectResponse
    {
        $live = Game::live()->limit(2)->pluck('id');

        return $live->count() === 1
            ? redirect()->route('games.show', $live->first())
            : redirect()->route('queue.index');
    }

    public function groups(Request $request, Game $game): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:solids,swap'],
            'side' => ['required_if:action,solids', 'nullable', 'in:a,b'],
        ]);

        if ($data['action'] === 'swap') {
            $this->table->swapGroups($game);
            $message = 'Groups swapped.';
        } else {
            $this->table->assignSolids($game, $data['side']);
            $game->load('players');
            $message = $game->sideLabel($data['side']).' have solids.';
        }

        return $this->backToTable($game, $message);
    }

    public function newRack(Game $game): RedirectResponse
    {
        $this->table->openTable($game);

        return $this->backToTable($game, 'New rack. The table is open.');
    }

    public function undo(Game $game): RedirectResponse
    {
        $shown = $this->table->undo($game);

        return $this->backToTable($shown, 'Last action undone.');
    }

    public function rackWin(Request $request, Game $game): RedirectResponse
    {
        $data = $request->validate(['side' => ['required', 'in:a,b']]);

        if (! $game->isScorekeeper()) {
            return $this->backToTable($game);
        }

        $game->load('players');
        $winner = $game->sideLabel($data['side']);
        $next = $this->table->recordRackWin($game, $data['side']);

        return $this->backToTable($next, "{$winner} won the rack. Next rack: the table is open.");
    }

    /**
     * Scorekeeper: stop the match. The unplayed rack on the table is dropped;
     * racks already won stay in history.
     */
    public function endMatch(Game $game): RedirectResponse
    {
        if (! $game->isLive() || ! $game->isScorekeeper()) {
            return $this->backToTable($game);
        }

        $game->load('players');
        $summary = sprintf('Match over: %s %d, %s %d.',
            $game->sideLabel('a'), $game->racksWon('a'), $game->sideLabel('b'), $game->racksWon('b'));

        $game->players()->detach();
        $game->delete();

        return redirect()->route('queue.index')->with('status', $summary);
    }

    public function reopen(Game $game): RedirectResponse
    {
        if (! $this->table->reopen($game)) {
            return redirect()->route('games.show', $game)
                ->with('status', 'That result can no longer be undone: the next rack has started.');
        }

        return $this->backToTable($game, 'Result undone. The game is back on the table.');
    }

    private function backToTable(Game $game, ?string $message = null): RedirectResponse
    {
        $redirect = redirect()->route('games.show', $game);

        return $message ? $redirect->with('status', $message) : $redirect;
    }
}
