<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The language a plan's post is written in: its titles, its description
     * and most of its comments. A site locale code; every plan there is, and
     * every new one until it is given another, is in the project's default
     * language.
     */
    public function up(): void
    {
        $default = config('locales.default');

        Schema::table('studio_plans', function (Blueprint $table) use ($default) {
            $table->string('language', 12)->default(is_string($default) && $default !== '' ? $default : 'en');
        });
    }

    public function down(): void
    {
        Schema::table('studio_plans', function (Blueprint $table) {
            $table->dropColumn('language');
        });
    }
};
