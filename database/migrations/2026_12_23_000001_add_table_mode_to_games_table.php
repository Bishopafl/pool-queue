<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Table Mode: how a game is played (quick / score / tally) and a small undo stack.
     * Games recorded before this change counted pocketed balls, so they default to "tally".
     */
    public function up(): void
    {
        Schema::table('games', function (Blueprint $table) {
            $table->string('play_mode', 10)->default('tally')->after('game_type');
            $table->text('undo_stack')->nullable()->after('notes');
        });
    }

    public function down(): void
    {
        Schema::table('games', function (Blueprint $table) {
            $table->dropColumn(['play_mode', 'undo_stack']);
        });
    }
};
