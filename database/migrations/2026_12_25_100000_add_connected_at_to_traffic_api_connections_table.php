<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // When a connection's key was typed in, which a key that lives a
        // year is counted from: the row is kept through a reconnect, so when
        // it was made says only when the first one was. A connection from
        // before starts from that, the earliest it can be — its key is said
        // to end too soon rather than too late. A handful of rows, one a
        // source, and a nullable column added in place on every engine.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("set local lock_timeout = '5s'");
        }

        Schema::table('traffic_api_connections', function (Blueprint $table) {
            $table->dateTime('connected_at')->nullable();
        });

        DB::table('traffic_api_connections')->update(['connected_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('traffic_api_connections', function (Blueprint $table) {
            $table->dropColumn('connected_at');
        });
    }
};
