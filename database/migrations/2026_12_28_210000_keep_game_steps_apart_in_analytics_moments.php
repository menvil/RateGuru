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

        // The version of the game a step was done in: what its rounds and
        // the steps of its flow are is the version's to say. By id only.
        Schema::table('analytics_moments', function (Blueprint $table) {
            $table->unsignedBigInteger('version_id')->nullable();
        });

        // Which step of the flow it was, by its key: two of one type are told
        // apart. None in what was recorded before.
        Schema::table('game_events', function (Blueprint $table) {
            $table->string('step_key', 40)->nullable();
        });

        // The medals given on a day.
        Schema::table('engagement_medal_awards', function (Blueprint $table) {
            $table->index('awarded_at', 'engagement_medal_awards_awarded_index');
        });
    }

    public function down(): void
    {
        Schema::table('engagement_medal_awards', function (Blueprint $table) {
            $table->dropIndex('engagement_medal_awards_awarded_index');
        });

        Schema::table('game_events', function (Blueprint $table) {
            $table->dropColumn('step_key');
        });

        Schema::table('analytics_moments', function (Blueprint $table) {
            $table->dropColumn('version_id');
        });
    }
};
