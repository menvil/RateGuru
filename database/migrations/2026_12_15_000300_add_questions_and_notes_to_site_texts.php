<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A note for translators on a line of the site's own text — what it means,
 * where it shows, what to keep — written by an administrator and shown to
 * everyone who translates the line, in every language. It never goes into
 * lang/ nor into a batch file. And a question about a line, asked like a
 * suggestion and answered by an administrator: its answer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_text_notes', function (Blueprint $table) {
            $table->id();

            // The line's key as __() takes it; one note a line, whatever the language.
            $table->string('key', 191)->unique();
            $table->text('note');

            // Who wrote it last. An account is never deleted, only made a tombstone, so the note keeps naming it.
            $table->foreignId('updated_by')->index()->constrained('users')->restrictOnDelete();

            $table->timestamps();
        });

        Schema::table('site_text_suggestions', function (Blueprint $table) {
            // A question's answer, from the administrator who decided it.
            $table->text('answer')->nullable()->after('reason');
        });
    }

    public function down(): void
    {
        Schema::table('site_text_suggestions', function (Blueprint $table) {
            $table->dropColumn('answer');
        });

        Schema::dropIfExists('site_text_notes');
    }
};
