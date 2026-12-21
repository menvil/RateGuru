<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('engagement_medal_awards', function (Blueprint $table) {
            // The awards not told yet, read every few minutes for the summaries (TellMedalSummariesAction).
            $table->index('notified_at');
            // A medal's latest awards, for who earned it recently on its page.
            $table->index(['medal_id', 'awarded_at']);
        });
    }

    public function down(): void
    {
        Schema::table('engagement_medal_awards', function (Blueprint $table) {
            $table->dropIndex(['notified_at']);
            $table->dropIndex(['medal_id', 'awarded_at']);
        });
    }
};
