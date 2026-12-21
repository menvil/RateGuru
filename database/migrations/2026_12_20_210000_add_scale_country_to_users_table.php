<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Sizes and units: the country whose regional scales a member sees
        // (ScaleCountryPreference), a code of App\Support\Geo\Countries, or
        // "auto" once they chose the country they are in; null while they
        // have chosen nothing, when a browser's choice may still be brought in.
        Schema::table('users', function (Blueprint $table) {
            $table->string('scale_country', 4)->nullable()->after('content_mode');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('scale_country');
        });
    }
};
