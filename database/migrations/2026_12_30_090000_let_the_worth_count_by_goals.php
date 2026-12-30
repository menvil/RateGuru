<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("set local lock_timeout = '5s'");
        }

        // Whether what a visit under the set is worth is counted by the goals
        // with a price (GoalWorth) rather than by the chance of an account
        // (StepWorth). In the set, so that a change of it is a new set: every
        // visit goes on being counted as when it came.
        Schema::table('traffic_price_sets', function (Blueprint $table) {
            $table->boolean('by_goals')->default(false);
        });

        // The goals with a price a visit brought, but the three told by its
        // own marks (BuiltInGoal::price()): each once, at the first time it
        // was reached. Of visits counted by goals only.
        Schema::create('traffic_visit_goals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('visit_id')->constrained('traffic_visits')->cascadeOnDelete();
            // A funnel is only ever marked deleted: what a visit brought is still worth what the visit's own prices say.
            $table->foreignId('goal_id')->constrained('funnels')->restrictOnDelete();
            $table->dateTime('reached_at');

            $table->unique(['visit_id', 'goal_id'], 'traffic_visit_goals_visit_goal_unique');
            $table->index('goal_id', 'traffic_visit_goals_goal_index');
        });

        // The last of the moments the goals visits brought were looked for in
        // (RecordGoalsReachedAction).
        Schema::table('analytics_rollup_states', function (Blueprint $table) {
            $table->unsignedBigInteger('goals_recorded_to')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('analytics_rollup_states', function (Blueprint $table) {
            $table->dropColumn('goals_recorded_to');
        });

        Schema::dropIfExists('traffic_visit_goals');

        Schema::table('traffic_price_sets', function (Blueprint $table) {
            $table->dropColumn('by_goals');
        });
    }
};
