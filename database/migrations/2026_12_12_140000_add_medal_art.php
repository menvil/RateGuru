<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A medal's picture, and each tier's own for a medal in tiers; none draws the placeholder.
        Schema::table('engagement_medals', function (Blueprint $table) {
            $table->foreignId('art_asset_id')->nullable()->after('xp')->constrained('media_assets')->restrictOnDelete();
        });

        Schema::table('engagement_medal_tiers', function (Blueprint $table) {
            $table->foreignId('art_asset_id')->nullable()->after('xp')->constrained('media_assets')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('engagement_medal_tiers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('art_asset_id');
        });

        Schema::table('engagement_medals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('art_asset_id');
        });
    }
};
