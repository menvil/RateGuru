<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A deleted account's browsers are given new hashes everywhere they
        // are stored (ForgetAccountBrowsersAction), and an event a visitor
        // made outside any attempt or assignment — a share of a result page
        // — is found by its browser alone. Without this every account
        // deletion would read the whole table. An index alone, so SQLite
        // adds it in place.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("set local lock_timeout = '5s'");
        }

        Schema::table('game_events', function (Blueprint $table) {
            $table->index('visitor_hash', 'game_events_visitor_index');
        });
    }

    public function down(): void
    {
        Schema::table('game_events', function (Blueprint $table) {
            $table->dropIndex('game_events_visitor_index');
        });
    }
};
