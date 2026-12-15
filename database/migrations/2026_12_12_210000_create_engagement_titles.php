<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Titles (docs/architecture/engagement.md, "Titles"): a word by a member's
 * nickname — status, not points — unlocked by a medal or one of its tiers, a
 * site level, or a place on a leaderboard when its period closes; kept once
 * unlocked, or held by one member at a time and passed to the next winner.
 * Who holds each, and the one each member chose to show.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('engagement_titles', function (Blueprint $table) {
            $table->id();
            $table->string('key', 64)->unique();
            $table->string('name', 24);
            $table->jsonb('name_translations')->nullable();
            // What unlocks it: {type: medal, medal, tier} | {type: level, level} | {type: place, board, place}.
            $table->jsonb('unlock');
            $table->string('kind', 16)->default('permanent');
            $table->string('status', 16)->default('draft');
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('engagement_title_holders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('title_id')->constrained('engagement_titles')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('unlocked_at');
            // A holder title passed to someone else.
            $table->timestamp('lost_at')->nullable();
            $table->timestamps();

            $table->unique(['title_id', 'user_id']);
            $table->index(['user_id', 'lost_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('shown_title_id')->nullable()->after('show_level')->constrained('engagement_titles')->nullOnDelete();
            // Who shows a title, counted on the admin's pages: an index of its own, as not every engine makes one for a
            // foreign key.
            $table->index('shown_title_id');
        });
    }

    public function down(): void
    {
        // Its key, then its own index, then the column: SQLite will not drop a column an index still names, and MySQL
        // will not drop an index a foreign key still uses.
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['shown_title_id']);
            $table->dropIndex(['shown_title_id']);
            $table->dropColumn('shown_title_id');
        });
        Schema::dropIfExists('engagement_title_holders');
        Schema::dropIfExists('engagement_titles');
    }
};
