<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A Persona's written character goes: the generation picks Personas by
     * language and types in their habits, and no longer reads a short
     * description, a character, a speech style, topics or what one never
     * writes about. Nothing else of any account changes.
     */
    public function up(): void
    {
        Schema::table('persona_profiles', function (Blueprint $table) {
            $table->dropColumn(['short_description', 'character', 'speech_style', 'topics', 'never_writes_about']);
        });
    }

    public function down(): void
    {
        Schema::table('persona_profiles', function (Blueprint $table) {
            $table->string('short_description', 500)->nullable();
            $table->string('character', 2000)->nullable();
            $table->string('speech_style', 2000)->nullable();
            $table->string('topics', 2000)->nullable();
            $table->string('never_writes_about', 2000)->nullable();
        });
    }
};
