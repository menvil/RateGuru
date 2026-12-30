<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whether what a visit under a set of prices is worth is counted by the goals
 * with a price (GoalWorth) rather than by the chance of an account
 * (StepWorth). In the set, so that a change of it is a new set: every visit
 * goes on being counted as when it came. Alone, as each change of a table the
 * visits arriving write or read is: two in one transaction could wait for a
 * visit that waits for them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("set local lock_timeout = '5s'");
        }

        Schema::table('traffic_price_sets', function (Blueprint $table) {
            $table->boolean('by_goals')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('traffic_price_sets', function (Blueprint $table) {
            $table->dropColumn('by_goals');
        });
    }
};
