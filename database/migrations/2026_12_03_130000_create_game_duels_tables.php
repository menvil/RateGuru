<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One fight of an attempt's Duel: a rival on its ladder — the rival's
        // place, its Persona, the frozen set it plays and its target — or a
        // rematch with the same rival on another set. Its answers are scored
        // against the version's snapshot, as the game's are. The Duel's
        // fights go with their attempt, so a guest who signs up takes them.
        Schema::create('game_duels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attempt_id')->constrained('game_attempts')->cascadeOnDelete();
            $table->unsignedSmallInteger('rung');
            // A Persona's account is anonymised in place, never deleted; the
            // reference only keeps a fight from pointing at a row removed by hand.
            $table->foreignId('persona_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('set_key', 20);
            $table->unsignedSmallInteger('target');
            $table->boolean('is_rematch')->default(false);
            $table->string('status', 20);
            $table->unsignedSmallInteger('rounds_answered')->default(0);
            $table->unsignedSmallInteger('player_matches')->default(0);
            $table->timestamp('started_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['attempt_id', 'rung']);
        });

        // A fight's answers, one per round, as game_answers holds an attempt's.
        Schema::create('game_duel_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('duel_id')->constrained('game_duels')->cascadeOnDelete();
            $table->unsignedSmallInteger('round_index');
            $table->string('round_key', 40);
            $table->unsignedTinyInteger('option_position');
            $table->string('outcome', 20);
            $table->timestamp('answered_at');
            $table->timestamps();

            $table->unique(['duel_id', 'round_index']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_duel_answers');
        Schema::dropIfExists('game_duels');
    }
};
