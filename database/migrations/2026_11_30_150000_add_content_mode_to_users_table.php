<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Which posts a member's feed shows (FeedContentMode): all, sfw or
        // nsfw; null until they choose, when the site's default applies.
        Schema::table('users', function (Blueprint $table) {
            $table->string('content_mode', 10)->nullable()->after('theme_preference');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('content_mode');
        });
    }
};
