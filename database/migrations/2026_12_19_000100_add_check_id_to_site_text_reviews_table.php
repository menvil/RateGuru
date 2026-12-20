<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each check of a line gets an id of its own, a new one every time the line
 * is checked — by the same translator twice within one second too — so Review
 * again, taking back the check a page showed, never takes back one made since
 * (SiteTextReview::stamp()). A check made before has none, and is told by who
 * made it and when, as it was.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_text_reviews', function (Blueprint $table) {
            $table->uuid('check_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('site_text_reviews', function (Blueprint $table) {
            $table->dropColumn('check_id');
        });
    }
};
