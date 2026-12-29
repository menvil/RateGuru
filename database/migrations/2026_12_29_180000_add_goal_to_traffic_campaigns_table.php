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

        // The goal a campaign is judged by where each is judged by its own
        // (Traffic sources → Campaigns by goal): none for the confirmed
        // account, as every campaign was before. A goal a campaign has is
        // archived, never deleted; deleting one only marks it, so the key
        // is a second guard.
        Schema::table('traffic_campaigns', function (Blueprint $table) {
            $table->foreignId('goal_id')->nullable()->constrained('funnels')->restrictOnDelete();
            $table->index('goal_id', 'traffic_campaigns_goal_index');
        });
    }

    public function down(): void
    {
        Schema::table('traffic_campaigns', function (Blueprint $table) {
            $table->dropForeign(['goal_id']);
            $table->dropIndex('traffic_campaigns_goal_index');
            $table->dropColumn('goal_id');
        });
    }
};
