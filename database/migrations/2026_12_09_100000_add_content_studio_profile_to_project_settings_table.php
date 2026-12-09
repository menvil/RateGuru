<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_settings', function (Blueprint $table) {
            // What the site is, in the administrator's words, at the head of
            // every instruction Content Studio's generation sends
            // (StudioProjectProfile). Null until written: a neutral line about
            // a photo-rating site stands in for it. A column of its own, so
            // that applying a preset never resets it.
            $table->text('content_studio_profile')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('project_settings', function (Blueprint $table) {
            $table->dropColumn('content_studio_profile');
        });
    }
};
