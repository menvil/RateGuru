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

        Schema::table('users', function (Blueprint $table) {
            // When the person confirmed they are 18 or older and accepted the terms and the privacy policy: ticked on
            // the email sign-up form, or by continuing with Google or Facebook beside the notice that says so. None for
            // an account made before sign-up asked.
            $table->dateTime('terms_accepted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('terms_accepted_at');
        });
    }
};
