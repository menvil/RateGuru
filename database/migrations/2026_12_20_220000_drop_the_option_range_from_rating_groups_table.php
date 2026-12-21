<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The checks the range had, dropped before its columns. */
    private const array CHECKS = [
        'rating_groups_option_range_check',
        'rating_groups_min_options_bounds_check',
        'rating_groups_max_options_bounds_check',
    ];

    public function up(): void
    {
        // A group no longer sets how many active options it takes: every
        // active group takes from RatingGroup::FEWEST_OPTIONS to MOST_OPTIONS.
        // SQLite takes a CHECK only with its table and keeps a column a CHECK
        // reads (docs/architecture/games.md, "Database checks"): there the
        // columns stay, with their defaults, read by nothing.
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        // IF EXISTS: a table restored or repaired without one of them still loses the columns.
        foreach (self::CHECKS as $check) {
            DB::statement("ALTER TABLE rating_groups DROP CONSTRAINT IF EXISTS {$check}");
        }

        Schema::table('rating_groups', function (Blueprint $table) {
            $table->dropColumn(['min_options', 'max_options']);
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        Schema::table('rating_groups', function (Blueprint $table) {
            $table->unsignedTinyInteger('min_options')->default(2);
            $table->unsignedTinyInteger('max_options')->default(15);
        });

        DB::statement('ALTER TABLE rating_groups ADD CONSTRAINT rating_groups_option_range_check CHECK (min_options <= max_options)');
        DB::statement('ALTER TABLE rating_groups ADD CONSTRAINT rating_groups_min_options_bounds_check CHECK (min_options >= 0 AND min_options <= 255)');
        DB::statement('ALTER TABLE rating_groups ADD CONSTRAINT rating_groups_max_options_bounds_check CHECK (max_options >= 0 AND max_options <= 255)');
    }
};
