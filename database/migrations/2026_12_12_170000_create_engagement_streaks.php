<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Engagement's settings that are one value each (docs/architecture/engagement.md): the streaks' first.
        Schema::create('engagement_settings', function (Blueprint $table) {
            $table->string('key', 40)->primary();
            $table->json('value');
            $table->timestamps();
        });

        // Each member's streak (docs/architecture/engagement.md, "Streaks"): the days in a row it is at, its best,
        // the last day it counted, the freezes the member holds, and the day they were last reminded.
        Schema::create('engagement_streaks', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('current')->default(0);
            $table->unsignedInteger('best')->default(0);
            $table->string('last_day', 10)->nullable();
            $table->unsignedSmallInteger('freezes')->default(0);
            $table->string('reminded_day', 10)->nullable();
            // The week its freezes were last given for (`2026-w50`): a run asked again that week gives none.
            $table->string('freezes_week', 10)->nullable();
            $table->timestamps();

            $table->index(['last_day', 'current'], 'engagement_streaks_last_day_current_index');
        });

        // The days frozen across members lately, for Engagement → Streaks: by signal and day.
        Schema::table('engagement_facts', function (Blueprint $table) {
            $table->index(['signal', 'local_day'], 'engagement_facts_signal_local_day_index');
        });

        $now = CarbonImmutable::now();
        DB::table('engagement_settings')->insert(['key' => 'streaks', 'value' => json_encode([
            'acts' => ['vote', 'comment', 'post', 'game', 'duel'],
            'free_each_week' => 1,
            'most_freezes' => 2,
            'freeze_every_week_kept' => true,
            'remind' => true,
            'remind_at' => '20:00',
        ]), 'created_at' => $now, 'updated_at' => $now]);

        // The Loyalty medals count the streak's days — a day a freeze kept included — rather than days merely active.
        foreach (DB::table('engagement_medals')->whereIn('key', ['welcome-back', 'getting-warm', 'weekly-guru', 'true-believer', 'legendary-loyalty', 'eternal-guru'])->get(['id', 'condition']) as $medal) {
            $condition = json_decode((string) $medal->condition, true);

            if (is_array($condition) && ($condition['rows'][0]['signal'] ?? null) === 'day.active') {
                $condition['rows'][0]['signal'] = 'streak.day';
                DB::table('engagement_medals')->where('id', $medal->id)->update(['condition' => json_encode($condition)]);
            }
        }

        // The signals the medals read, read again: written past the model, its own hook does not forget them.
        Cache::forget('engagement.medal_signals');
    }

    public function down(): void
    {
        foreach (DB::table('engagement_medals')->whereIn('key', ['welcome-back', 'getting-warm', 'weekly-guru', 'true-believer', 'legendary-loyalty', 'eternal-guru'])->get(['id', 'condition']) as $medal) {
            $condition = json_decode((string) $medal->condition, true);

            if (is_array($condition) && ($condition['rows'][0]['signal'] ?? null) === 'streak.day') {
                $condition['rows'][0]['signal'] = 'day.active';
                DB::table('engagement_medals')->where('id', $medal->id)->update(['condition' => json_encode($condition)]);
            }
        }

        // Read again as on the way up: written past the model, its own hook does not forget them.
        Cache::forget('engagement.medal_signals');

        Schema::table('engagement_facts', function (Blueprint $table) {
            $table->dropIndex('engagement_facts_signal_local_day_index');
        });
        Schema::dropIfExists('engagement_streaks');
        Schema::dropIfExists('engagement_settings');
    }
};
