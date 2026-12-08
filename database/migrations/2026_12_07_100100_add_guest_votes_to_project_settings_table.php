<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_settings', function (Blueprint $table) {
            // Whether guests vote, and how their waiting votes are shown (App\Support\Votes\GuestVoteSettings).
            // Null until an administrator saves it: ProjectSettingsManager reads the defaults under whatever it
            // holds. A column of its own, so that applying a preset never resets it.
            $table->json('guest_votes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('project_settings', function (Blueprint $table) {
            $table->dropColumn('guest_votes');
        });
    }
};
