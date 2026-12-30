<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A conversion of a goal of Analytics → Funnels, once per visit and goal: the
 * goal, and at which of its steps the network was told when not at the last.
 * `goal_key` is the goal again, 0 for an event of the visit's own: a unique
 * index takes two empty goals for different ones. The indexes come next, built
 * while conversions are written.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("set local lock_timeout = '5s'");
        }

        Schema::table('traffic_conversions', function (Blueprint $table) {
            $table->foreignId('goal_id')->nullable()->constrained('funnels')->restrictOnDelete();
            $table->unsignedBigInteger('goal_key')->default(0);
            $table->unsignedTinyInteger('goal_step')->nullable();

        });
    }

    public function down(): void
    {
        Schema::table('traffic_conversions', function (Blueprint $table) {
            $table->dropForeign(['goal_id']);
            $table->dropColumn(['goal_id', 'goal_key', 'goal_step']);
        });
    }
};
