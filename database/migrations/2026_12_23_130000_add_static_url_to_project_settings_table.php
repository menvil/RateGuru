<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The address the scripts, styles and fonts of the site's pages are served
     * from (docs/architecture/static-files.md): `https://static.example.com`.
     * Null, as every site starts, is the site's own.
     */
    public function up(): void
    {
        Schema::table('project_settings', function (Blueprint $table): void {
            $table->string('static_url')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('project_settings', function (Blueprint $table): void {
            $table->dropColumn('static_url');
        });
    }
};
