<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('games', function (Blueprint $table) {
            // When the administrators were told that the live game stopped, a post it shows having left the site
            // (games:tell-of-stopped). Null while it plays, so each stop is told once.
            $table->dateTime('stopped_told_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('games', function (Blueprint $table) {
            $table->dropColumn('stopped_told_at');
        });
    }
};
