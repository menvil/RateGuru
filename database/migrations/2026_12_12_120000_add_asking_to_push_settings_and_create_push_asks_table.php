<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // When the site asks a person to turn notifications on
        // (docs/architecture/push.md, "Asking"): the moments it asks at, and how
        // long it stays quiet after "Not now".
        Schema::table('push_settings', function (Blueprint $table) {
            $table->json('ask_moments')->nullable()->after('mode');
            $table->unsignedSmallInteger('ask_again_days')->default(14)->after('ask_moments');
        });

        // What became of each time the site asked: shown, then Notify me or
        // Not now, then what the browser answered. Kept 400 days, as counts
        // (push:purge).
        Schema::create('push_asks', function (Blueprint $table) {
            $table->id();
            $table->dateTime('occurred_at');
            // PushAskMoment, PushAskStep, PushPlatform, PushBrowser.
            $table->string('moment', 12);
            $table->string('step', 12);
            $table->string('platform', 12);
            $table->string('browser', 12);

            $table->index('occurred_at', 'push_asks_occurred_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_asks');

        Schema::table('push_settings', function (Blueprint $table) {
            $table->dropColumn(['ask_moments', 'ask_again_days']);
        });
    }
};
