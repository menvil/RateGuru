<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Up to which moment the evening's summary counted a member's votes and followers
        // (TellActivitySummariesAction); null until it first did.
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('activity_told_until')->nullable()->after('notices_off');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('activity_told_until');
        });
    }
};
