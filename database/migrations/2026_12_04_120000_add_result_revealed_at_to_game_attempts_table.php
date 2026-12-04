<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When a guest chose to see a result its Full Result hid until they
     * signed up ("Not now — show my result"): the result is theirs on that
     * attempt from then on, whatever page they come back to.
     */
    public function up(): void
    {
        // Added in place on SQLite: a table SQLite rebuilds loses the CHECKs
        // on its audience, status and account outcome.
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('alter table "game_attempts" add column "result_revealed_at" datetime');

            return;
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("set local lock_timeout = '5s'");
        }

        Schema::table('game_attempts', function (Blueprint $table) {
            $table->dateTime('result_revealed_at')->nullable()->after('onward_at');
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('alter table "game_attempts" drop column "result_revealed_at"');

            return;
        }

        Schema::table('game_attempts', function (Blueprint $table) {
            $table->dropColumn('result_revealed_at');
        });
    }
};
