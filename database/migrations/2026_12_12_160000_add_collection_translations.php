<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A collection's name in each language besides English: Translation Center's, by language code.
        Schema::table('engagement_collections', function (Blueprint $table) {
            $table->json('name_translations')->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('engagement_collections', function (Blueprint $table) {
            $table->dropColumn('name_translations');
        });
    }
};
