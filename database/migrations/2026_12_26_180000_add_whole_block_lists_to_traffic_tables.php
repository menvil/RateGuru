<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // For networks that take a campaign's block list only whole (docs/
        // architecture/traffic.md, "Lists sent whole"): the administrator's
        // word that RateGuru may replace lists it can't read, kept on the
        // connection and gone with it; a campaign's list as its network last
        // showed it, which a change is written from, when that was and when it
        // was last called about it, for a network that takes a call an hour;
        // which request of a block a campaign answered, since its campaigns'
        // turns come apart; and whether a campaign was sent a block with
        // nothing known of what came of it, whatever else is said of it there.
        // Added in place on every engine, waited for briefly, never behind a
        // long write.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("set local lock_timeout = '5s'");
        }

        Schema::table('traffic_api_connections', function (Blueprint $table) {
            $table->boolean('may_replace_block_lists')->default(false);
        });

        Schema::table('traffic_campaigns', function (Blueprint $table) {
            $table->json('block_list_seen')->nullable();
            $table->dateTime('block_list_seen_at')->nullable();
            $table->dateTime('block_list_called_at')->nullable();
        });

        Schema::table('traffic_block_listings', function (Blueprint $table) {
            $table->unsignedInteger('request_version')->nullable();
            $table->boolean('maybe_listed')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('traffic_block_listings', function (Blueprint $table) {
            $table->dropColumn(['request_version', 'maybe_listed']);
        });

        Schema::table('traffic_campaigns', function (Blueprint $table) {
            $table->dropColumn(['block_list_seen', 'block_list_seen_at', 'block_list_called_at']);
        });

        Schema::table('traffic_api_connections', function (Blueprint $table) {
            $table->dropColumn('may_replace_block_lists');
        });
    }
};
