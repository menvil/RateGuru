<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Leaderboards (docs/architecture/engagement.md, "Leaderboards"): a board
 * ranks members by one measure — a game's points, its accuracy, XP — over a
 * period of UTC days; members' scores of the period as their facts come; who
 * passed whom, for the "overtaken" push; and, when a period closes, the places
 * fixed and the period's record.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('engagement_boards', function (Blueprint $table) {
            $table->id();
            $table->string('key', 64)->unique();
            $table->string('name', 60);
            $table->jsonb('name_translations')->nullable();
            // The game it ranks; null for the whole site.
            $table->foreignId('game_id')->nullable()->constrained()->nullOnDelete();
            $table->string('measure', 16);
            // Accuracy ranks a member once they answered this many rounds in the period.
            $table->unsignedInteger('min_rounds')->default(50);
            $table->string('period', 16);
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            // The countries of members it ranks, ISO 3166-1 alpha-2; null for every country.
            $table->jsonb('countries')->nullable();
            // Personas fill it until this many members play; 0 never.
            $table->unsignedInteger('personas_until')->default(0);
            // At close: places 1 to `up_to` given a medal.
            $table->jsonb('awards')->nullable();
            $table->string('status', 16)->default('draft');
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->index('status');
        });

        Schema::create('engagement_board_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('board_id')->constrained('engagement_boards')->cascadeOnDelete();
            $table->string('period', 16);
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Points or XP; accuracy in hundredths of a percent.
            $table->bigInteger('score');
            // A Persona's, kept while it fills the board (FillBoardsWithPersonasAction); a member's otherwise.
            $table->boolean('persona')->default(false);
            $table->timestamps();

            $table->unique(['board_id', 'period', 'user_id']);
            $table->index(['board_id', 'period', 'score']);
            $table->index('user_id');
        });

        // A member passed by another on a board's period, once a day a pair.
        Schema::create('engagement_board_overtakes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('board_id')->constrained('engagement_boards')->cascadeOnDelete();
            $table->string('period', 16);
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('by_user_id')->constrained('users')->cascadeOnDelete();
            $table->date('day');
            $table->timestamp('at');

            $table->unique(['board_id', 'period', 'user_id', 'by_user_id', 'day'], 'engagement_board_overtakes_pair_day_unique');
            $table->index(['user_id', 'at']);
            $table->index('by_user_id');
            // What is let go each hour: older than the days a push may still read.
            $table->index('at');
        });

        Schema::create('engagement_board_places', function (Blueprint $table) {
            $table->id();
            $table->foreignId('board_id')->constrained('engagement_boards')->cascadeOnDelete();
            $table->string('period', 16);
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('place');
            $table->bigInteger('score');
            $table->timestamp('created_at')->nullable();

            $table->unique(['board_id', 'period', 'user_id']);
            $table->index(['board_id', 'period', 'place']);
            $table->index('user_id');
        });

        // A period of a board closed: when, and how many members it placed.
        Schema::create('engagement_board_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('board_id')->constrained('engagement_boards')->cascadeOnDelete();
            $table->string('period', 16);
            $table->timestamp('closed_at');
            $table->unsignedInteger('members')->default(0);
            // When its places were told as facts and its medals given: null until every one was, so a run that
            // failed part of the way is taken up again.
            $table->timestamp('told_at')->nullable();

            $table->unique(['board_id', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('engagement_board_periods');
        Schema::dropIfExists('engagement_board_places');
        Schema::dropIfExists('engagement_board_overtakes');
        Schema::dropIfExists('engagement_board_scores');
        Schema::dropIfExists('engagement_boards');
    }
};
