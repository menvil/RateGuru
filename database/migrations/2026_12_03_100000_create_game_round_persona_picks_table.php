<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The option a Content Studio Persona chose in a round of a content
        // set's draft: what a rival in a duel is measured by, and what a
        // Persona's result on the set is. One choice per Persona per round.
        // A published version keeps its own copy in its snapshot.
        Schema::create('game_round_persona_picks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('round_id')->constrained('game_rounds')->cascadeOnDelete();
            // An account is anonymised in place, never deleted, so this only
            // goes with a row removed by hand.
            $table->foreignId('persona_user_id')->constrained('users')->cascadeOnDelete();
            // The option's slot, as game_round_options.position: A is 0, B is 1.
            $table->unsignedTinyInteger('option_position');
            $table->timestamps();

            $table->unique(['round_id', 'persona_user_id']);
            $table->index('persona_user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_round_persona_picks');
    }
};
