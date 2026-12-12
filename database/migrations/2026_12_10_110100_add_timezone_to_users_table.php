<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // The member's time zone as their browser names it (`Europe/Berlin`), sent when it differs from the one
            // kept (SetMemberTimezoneAction). Engagement counts a member's days in it; null until a browser said.
            $table->string('timezone', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('timezone');
        });
    }
};
