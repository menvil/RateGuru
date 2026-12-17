<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a suggested change to the site's own text started from the
 * translation engine's draft, so an administrator deciding it knows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_text_suggestions', function (Blueprint $table) {
            $table->boolean('from_ai')->default(false)->after('why');
        });
    }

    public function down(): void
    {
        Schema::table('site_text_suggestions', function (Blueprint $table) {
            $table->dropColumn('from_ai');
        });
    }
};
