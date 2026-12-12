<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The translation glossary (docs/admin/translation-center.md, "Glossary"): a
 * term of the English and the form a translation must give it — in one
 * language, or `*` for every language, where a term kept as it is (RateGuru,
 * XP) is mapped to itself. Sent with every machine translation whose English
 * uses the term.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('translation_glossary_terms', function (Blueprint $table) {
            $table->id();
            $table->string('locale', 16);
            // As long as the translation engine takes a glossary entry (TranslationBatchRequest::MAX_GLOSSARY_ENTRY_LENGTH).
            $table->string('term', 100);
            $table->string('form', 100);
            $table->string('note', 300)->nullable();
            $table->timestamps();
        });

        // One term a language, whatever its case: "XP" and "xp" are the same term.
        DB::statement('CREATE UNIQUE INDEX translation_glossary_terms_locale_term_unique ON translation_glossary_terms (locale, lower(term))');
    }

    public function down(): void
    {
        Schema::dropIfExists('translation_glossary_terms');
    }
};
