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

        Schema::table('traffic_visits', function (Blueprint $table) {
            // When the landing page's script first reported what it measured (RecordVisitPresenceAction), seen or not:
            // what a share of seen, used and human-like visits is taken of, so visits no page measured — recorded
            // before pages measured, or whose report never came — count on neither side.
            $table->dateTime('measured_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('traffic_visits', function (Blueprint $table) {
            $table->dropColumn('measured_at');
        });
    }
};
