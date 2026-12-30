<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The goals with a price a visit brought, but the three told by its own marks
 * (BuiltInGoal::price()): each once, at the first time it was reached. Of
 * visits counted by goals only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("set local lock_timeout = '5s'");
        }

        Schema::create('traffic_visit_goals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('visit_id')->constrained('traffic_visits')->cascadeOnDelete();
            // A funnel is only ever marked deleted: what a visit brought is still worth what the visit's own prices say.
            $table->foreignId('goal_id')->constrained('funnels')->restrictOnDelete();
            $table->dateTime('reached_at');
            // The end of the last time it was reached that counts for the visit: nothing up to it is counted again.
            $table->dateTime('counted_to');

            $table->unique(['visit_id', 'goal_id'], 'traffic_visit_goals_visit_goal_unique');
            $table->index('goal_id', 'traffic_visit_goals_goal_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('traffic_visit_goals');
    }
};
