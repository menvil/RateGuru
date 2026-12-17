<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batches of accepted changes to the site's own text, handed to whoever makes
 * the next release as a downloaded file — made again from these rows on every
 * download, never stored. A batch is its number, who made it and when; the
 * changes are the accepted suggestions put in it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_text_batches', function (Blueprint $table) {
            $table->id();

            // Who made it. An account is never deleted, only made a tombstone, so the batch keeps naming it.
            $table->foreignId('created_by')->index()->constrained('users')->restrictOnDelete();

            $table->timestamps();
        });

        Schema::table('site_text_suggestions', function (Blueprint $table) {
            // The batch an accepted suggestion was put in; none until it is, or once taken out. A batch
            // is deleted only once nothing is left in it, so nothing ever loses its batch by accident.
            $table->foreignId('batch_id')->nullable()->after('accepted')->index()->constrained('site_text_batches')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('site_text_suggestions', function (Blueprint $table) {
            // The foreign key first, as MariaDB holds an index a foreign key uses; then the index, which
            // SQLite will not drop a column under.
            $table->dropForeign(['batch_id']);
            $table->dropIndex(['batch_id']);
            $table->dropColumn('batch_id');
        });

        Schema::dropIfExists('site_text_batches');
    }
};
