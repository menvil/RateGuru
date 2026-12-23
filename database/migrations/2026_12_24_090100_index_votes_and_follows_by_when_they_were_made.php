<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array TABLES = ['post_votes', 'comment_votes', 'follows'];

    public function up(): void
    {
        // The evening's summary asks whom the last two days brought a vote or a follower (ActivitySummaryQuery), every
        // ten minutes: without it, each time by reading the whole table.
        foreach (self::TABLES as $table) {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement("set local lock_timeout = '5s'");
            }

            Schema::table($table, function (Blueprint $blueprint) use ($table) {
                $blueprint->index('created_at', $table.'_created_at_index');
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $blueprint) use ($table) {
                $blueprint->dropIndex($table.'_created_at_index');
            });
        }
    }
};
