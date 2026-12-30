<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A goal of Analytics → Funnels as the goal of a game's flow, beside those the
 * game counts itself (`goal`): none for one of these, or for the goal the
 * flow's steps give it, as every flow had before. A version keeps in its
 * snapshot what the goal counted when it was published. A goal a flow has is
 * archived, never deleted; deleting one only marks it, so the key is a second
 * guard. An attempt keeps when such a goal was reached beside when it was
 * found: what counted for one play counts for no other. With it the last of
 * the moments such goals were looked for in
 * (MarkFlowGoalsReachedAction), and how many times in a row the next of them
 * were in vain, a goal failing.
 */
return new class extends Migration
{
    private const array TABLES = ['game_flows', 'game_versions'];

    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("set local lock_timeout = '5s'");
        }

        foreach (self::TABLES as $name) {
            // Added in place on SQLite: a table it rebuilds loses the CHECK on its status.
            if (DB::getDriverName() === 'sqlite') {
                DB::statement("alter table \"{$name}\" add column \"goal_id\" integer references \"funnels\" (\"id\") on delete restrict");
            } else {
                Schema::table($name, fn (Blueprint $table) => $table->foreignId('goal_id')->nullable()->constrained('funnels')->restrictOnDelete());
            }

            Schema::table($name, fn (Blueprint $table) => $table->index('goal_id', $name.'_goal_index'));
        }

        Schema::table('game_attempts', fn (Blueprint $table) => $table->dateTime('goal_done_at')->nullable());

        Schema::table('analytics_rollup_states', function (Blueprint $table) {
            $table->unsignedBigInteger('flow_goals_marked_to')->nullable();
            $table->unsignedSmallInteger('flow_goals_mark_tries')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('analytics_rollup_states', function (Blueprint $table) {
            $table->dropColumn(['flow_goals_marked_to', 'flow_goals_mark_tries']);
        });

        Schema::table('game_attempts', fn (Blueprint $table) => $table->dropColumn('goal_done_at'));

        foreach (self::TABLES as $name) {
            if (DB::getDriverName() === 'sqlite') {
                Schema::table($name, fn (Blueprint $table) => $table->dropIndex($name.'_goal_index'));
                DB::statement("alter table \"{$name}\" drop column \"goal_id\"");

                continue;
            }

            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->dropForeign(['goal_id']);
                $table->dropIndex($name.'_goal_index');
                $table->dropColumn('goal_id');
            });
        }
    }
};
