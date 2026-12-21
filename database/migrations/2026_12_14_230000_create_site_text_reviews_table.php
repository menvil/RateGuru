<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who checked each line of the site's own text in each language, and what it
 * read then: one row per language and line, replaced by the next check. The
 * English and the language's text as they were checked are kept whole, so a
 * release that changes either is told apart — and shown — as changed since.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_text_reviews', function (Blueprint $table) {
            $table->id();

            // The installed language checked, and the line's key as __() takes it: `mail.verify.action`.
            $table->string('locale', 35);
            $table->string('key', 191);

            // The English and the language's text the check was made on.
            $table->text('english');
            $table->text('translation');

            // Who checked it. An account is never deleted, only made a tombstone, so the check keeps naming it.
            $table->foreignId('reviewed_by')->nullable()->index()->constrained('users')->restrictOnDelete();
            $table->timestamp('reviewed_at');

            $table->timestamps();

            $table->unique(['locale', 'key'], 'site_text_reviews_locale_key_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_text_reviews');
    }
};
