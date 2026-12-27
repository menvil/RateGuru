<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Whose turn it is among a connection's days, for a network that
        // gives few reports an hour: moved on only by a day read, so one is
        // never missed for a turn that came late or failed. And the day a
        // network named no spend for though its clicks came, kept until that
        // day is read again. A handful of rows, one a source.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("set local lock_timeout = '5s'");
        }

        Schema::table('traffic_api_connections', function (Blueprint $table) {
            $table->unsignedSmallInteger('day_turn')->default(0);
            $table->char('unpaid_day', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('traffic_api_connections', function (Blueprint $table) {
            $table->dropColumn(['day_turn', 'unpaid_day']);
        });
    }
};
