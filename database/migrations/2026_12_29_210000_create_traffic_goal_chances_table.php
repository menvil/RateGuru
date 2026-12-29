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

        // The price of each goal that has one besides the three of the set's
        // own columns — a confirmed account, a first post, coming back:
        // {goal id: price with four decimals}, null with none.
        Schema::table('traffic_price_sets', function (Blueprint $table) {
            $table->json('goal_prices')->nullable();
        });

        // The goals a run has the chances of, {goal id: the version counted},
        // those that failed, {goal id: [the version, how many times]}, and
        // when the last of them was counted: null until all were asked once.
        Schema::table('traffic_chance_runs', function (Blueprint $table) {
            $table->json('goals')->nullable();
            $table->json('goals_failed')->nullable();
            $table->dateTime('goals_counted_at')->nullable();
        });

        // The chance that a new visitor who reached a step reaches a goal
        // with a price, for one slice, beside that of an account
        // (traffic_step_chances) and shrunk towards the slice above as it is.
        // Of the last runs only.
        Schema::create('traffic_goal_chances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('traffic_chance_runs')->cascadeOnDelete();
            $table->foreignId('goal_id')->constrained('funnels')->cascadeOnDelete();
            $table->string('slice_key', 120);
            $table->string('step', 24);
            $table->unsignedInteger('visitors');
            $table->unsignedInteger('reached');
            $table->decimal('chance', 10, 8);
            $table->boolean('thin');

            $table->unique(['run_id', 'slice_key', 'step', 'goal_id'], 'traffic_goal_chances_slice_step_unique');
            $table->index('goal_id', 'traffic_goal_chances_goal_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('traffic_goal_chances');

        Schema::table('traffic_chance_runs', function (Blueprint $table) {
            $table->dropColumn(['goals', 'goals_failed', 'goals_counted_at']);
        });

        Schema::table('traffic_price_sets', function (Blueprint $table) {
            $table->dropColumn('goal_prices');
        });
    }
};
