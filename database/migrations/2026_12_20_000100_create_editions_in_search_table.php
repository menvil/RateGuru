<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The language editions search engines are offered now, one row each
 * (docs/architecture/language-editions.md, "Search"): since when, and since
 * when its language has been short of fully translated, while it still is.
 * Kept in the database rather than the cache, which a deploy may flush, so an
 * edition keeps its place in search through a short gap in its translations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('editions_in_search', function (Blueprint $table) {
            $table->string('locale', 12)->primary();
            $table->timestamp('entered_at');
            $table->timestamp('failing_since')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('editions_in_search');
    }
};
