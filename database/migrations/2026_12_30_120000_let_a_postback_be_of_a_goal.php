<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A postback rule of a goal of Analytics → Funnels: which goal, at which of
 * its steps when not at the last, for which of the source's campaigns when
 * not for every one, and from when on what is reached is told.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("set local lock_timeout = '5s'");
        }

        Schema::table('traffic_postback_rules', function (Blueprint $table) {
            $table->foreignId('goal_id')->nullable()->constrained('funnels')->restrictOnDelete();
            $table->unsignedTinyInteger('goal_step')->nullable();
            $table->foreignId('campaign_id')->nullable()->constrained('traffic_campaigns')->restrictOnDelete();
            $table->dateTime('told_since')->nullable();

            $table->index('goal_id', 'traffic_postback_rules_goal_index');
            $table->index('campaign_id', 'traffic_postback_rules_campaign_index');
        });
    }

    public function down(): void
    {
        // The code before this knows no such event: a rule left would stop the source's editor from opening.
        DB::table('traffic_postback_rules')->where('event', 'funnel_goal')->delete();

        Schema::table('traffic_postback_rules', function (Blueprint $table) {
            $table->dropForeign(['goal_id']);
            $table->dropForeign(['campaign_id']);
            $table->dropIndex('traffic_postback_rules_goal_index');
            $table->dropIndex('traffic_postback_rules_campaign_index');
            $table->dropColumn(['goal_id', 'goal_step', 'campaign_id', 'told_since']);
        });
    }
};
