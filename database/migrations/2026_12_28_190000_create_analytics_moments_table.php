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

        // When each person took each step the site records (AnalyticsStep):
        // one narrow row a step, whatever table it was recorded in, so a
        // question about the order of steps and the time between them reads
        // one table. Written by analytics:refresh-visits only
        // (RefreshAnalyticsMomentsAction), and worked out again from what
        // was recorded, never the only place anything is kept.
        Schema::create('analytics_moments', function (Blueprint $table) {
            $table->id();
            // The person: a browser's number (AnalyticsVisitRow::key()), or a member's (account_attributions.person_key).
            $table->bigInteger('person_key');
            // A growing set: AnalyticsStep.
            $table->string('step', 24);
            // What it was done on — a post — or 0. By id only: it leaves by its own deletion rules.
            $table->unsignedBigInteger('subject')->default(0);
            // Which kind of the step it was — what opened the sign-in dialog — or nothing.
            $table->string('detail', 40)->default('');
            // Seconds since 1970, UTC: the time between two steps is a subtraction, on every engine.
            $table->unsignedInteger('happened_at');
            $table->char('day', 10);
            $table->foreignId('visit_id')->nullable()->constrained('traffic_visits')->cascadeOnDelete();
            // The session it was done in, by the id of the visit that began it.
            $table->unsignedBigInteger('session_id')->nullable();

            $table->index(['step', 'day'], 'analytics_moments_step_day_index');
            $table->index(['person_key', 'step', 'happened_at'], 'analytics_moments_person_index');
            $table->index('visit_id', 'analytics_moments_visit_index');
        });

        // How far the moments are, as the other rows of Analytics: the day
        // they were filled up to, when every day first was, and the last run
        // that wrote them — left behind by refreshed_at when a release that
        // writes none ran since (RefreshAnalyticsVisitsAction).
        Schema::table('analytics_rollup_states', function (Blueprint $table) {
            $table->char('moments_through', 10)->nullable();
            $table->dateTime('moments_filled_at')->nullable();
            $table->dateTime('moments_refreshed_at')->nullable();
            // Which steps that run knew (AnalyticsStep::known()): with others to keep, every day is written again.
            $table->char('moments_of', 32)->nullable();
        });

        // The number Analytics knows the member by, given once and kept: the
        // number of the browser they signed up in, so what that browser did
        // before is theirs — or one of their own when another account signed
        // up there first.
        Schema::table('account_attributions', function (Blueprint $table) {
            $table->bigInteger('person_key')->nullable();
            $table->unique('person_key', 'account_attributions_person_unique');
        });

        // When a vote and a rating answer that wait for an account were first
        // cast on the post on that visit: the waiting vote itself is deleted
        // once it counts or its days are over.
        Schema::table('traffic_visit_posts', function (Blueprint $table) {
            $table->dateTime('waiting_vote_at')->nullable();
            $table->dateTime('waiting_rating_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('traffic_visit_posts', function (Blueprint $table) {
            $table->dropColumn(['waiting_vote_at', 'waiting_rating_at']);
        });

        Schema::table('account_attributions', function (Blueprint $table) {
            $table->dropUnique('account_attributions_person_unique');
            $table->dropColumn('person_key');
        });

        Schema::table('analytics_rollup_states', function (Blueprint $table) {
            $table->dropColumn(['moments_through', 'moments_filled_at', 'moments_refreshed_at', 'moments_of']);
        });

        Schema::dropIfExists('analytics_moments');
    }
};
