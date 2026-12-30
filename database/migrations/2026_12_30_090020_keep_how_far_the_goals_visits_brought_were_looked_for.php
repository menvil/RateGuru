<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The last of the moments the goals visits brought were looked for in
 * (RecordGoalsReachedAction), and how many times in a row the next of them
 * were in vain, a goal failing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("set local lock_timeout = '5s'");
        }

        Schema::table('analytics_rollup_states', function (Blueprint $table) {
            $table->unsignedBigInteger('goals_recorded_to')->nullable();
            $table->unsignedSmallInteger('goals_record_tries')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('analytics_rollup_states', function (Blueprint $table) {
            $table->dropColumn(['goals_recorded_to', 'goals_record_tries']);
        });
    }
};
