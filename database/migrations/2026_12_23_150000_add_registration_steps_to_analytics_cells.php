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

        // The people of a cell a registration funnel counts: its new
        // visitors whose page ran, no crawler's (RegistrationFunnelQuery).
        // A nullable column, added in place on every engine.
        Schema::table('analytics_cells', function (Blueprint $table) {
            $table->binary('landed')->nullable();
        });

        // The people of a network day's visits no crawler made who took
        // each step a registration funnel counts, at three levels: the day
        // whole, by what opened the sign-in dialog, and by the reasons a
        // sign-up was refused (the mask of SignupRefusal bits a visit kept)
        // — each step's people of the level's visits a roaring bitmap of
        // their numbers (analytics_pids). Not split by any column a filter
        // names: what a person did counts on every visit of the period.
        Schema::create('analytics_funnel_cells', function (Blueprint $table) {
            $table->id();
            $table->string('level', 16);
            $table->char('network_day', 10);
            $table->string('auth_trigger', 16)->nullable();
            $table->unsignedSmallInteger('signup_refusals')->nullable();

            // Listed here, not read from RegistrationFunnel::DID: a migration keeps the schema it made, whatever that list says later.
            foreach (['auth_opened', 'register_form', 'signup_submitted', 'social_started', 'signed_up', 'account', 'activated', 'post_viewed', 'voted', 'signup_refused'] as $step) {
                $table->binary($step)->nullable();
            }

            $table->index(['level', 'network_day'], 'analytics_funnel_cells_level_day_index');
            $table->index('network_day', 'analytics_funnel_cells_day_index');
        });

        // The people a registration funnel counts who landed on a post's
        // own page, by day, device, the session's landing and the post —
        // what no level of the cells is split by.
        Schema::create('analytics_landing_post_cells', function (Blueprint $table) {
            $table->id();
            $table->char('network_day', 10);
            $table->string('device', 8)->nullable();
            $table->string('landing_key', 60)->nullable();
            $table->unsignedBigInteger('landing_post_id');
            $table->binary('landed')->nullable();

            $table->index('network_day', 'analytics_landing_post_cells_day_index');
            $table->index(['landing_post_id', 'network_day'], 'analytics_landing_post_cells_post_day_index');
        });

        // How far the registration steps are in the cells: the days written
        // before them have none, so the refresh writes every day's cells
        // again, the earliest first, and the funnel reads the rows until it
        // has (RefreshAnalyticsVisitsAction). And the last run of a refresh
        // that writes them — the moment it brought the rows up to date
        // (refreshed_at) — so a run of a release that doesn't, left behind
        // by refreshed_at, is told apart.
        Schema::table('analytics_rollup_states', function (Blueprint $table) {
            $table->char('funnel_cells_through', 10)->nullable();
            $table->dateTime('funnel_cells_filled_at')->nullable();
            $table->dateTime('funnel_refreshed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('analytics_rollup_states', function (Blueprint $table) {
            $table->dropColumn(['funnel_cells_through', 'funnel_cells_filled_at', 'funnel_refreshed_at']);
        });

        Schema::dropIfExists('analytics_landing_post_cells');
        Schema::dropIfExists('analytics_funnel_cells');

        Schema::table('analytics_cells', function (Blueprint $table) {
            $table->dropColumn('landed');
        });
    }
};
