<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Whether a member shows their level by their name: public by default, as the brief has it, and theirs to hide.
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('show_level')->default(true);
        });

        // A level's name in each language besides English: Translation Center's, by language code.
        Schema::table('engagement_ladder_steps', function (Blueprint $table) {
            $table->json('name_translations')->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('engagement_ladder_steps', function (Blueprint $table) {
            $table->dropColumn('name_translations');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('show_level');
        });
    }
};
