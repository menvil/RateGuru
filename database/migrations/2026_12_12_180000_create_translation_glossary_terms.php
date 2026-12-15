<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * The translation glossary (docs/architecture/translation-engine.md, "The request"): a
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
            // The term as it is compared — composed, in lower case (TranslationGlossaryTerm::keyOf()) — so "XP" and "xp",
            // or "Café" typed two ways, are one term a language, kept so by a unique index. Twice the term's length: "İ"
            // in lower case is two characters. Compared byte for byte on MySQL and MariaDB, whose default collation would
            // take "cafe" and "café" for one key (docs/architecture/database-support.md, "Engine-specific exceptions").
            $key = $table->string('term_key', 200);

            if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                $key->collation('utf8mb4_bin');
            }
            $table->string('form', 100);
            $table->string('note', 300)->nullable();
            $table->timestamps();

            $table->unique(['locale', 'term_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('translation_glossary_terms');
    }
};
