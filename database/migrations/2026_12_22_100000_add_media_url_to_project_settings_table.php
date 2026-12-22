<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_settings', function (Blueprint $table) {
            // The address pictures and video are served from, as https://media.example.com (docs/architecture/media.md,
            // "The media address"). Null: from the disk's own address, as before the setting. A column of its own, so
            // that applying a preset never resets it.
            $table->string('media_url')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('project_settings', function (Blueprint $table) {
            $table->dropColumn('media_url');
        });
    }
};
