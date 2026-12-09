<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Content Studio's sample library itself: real titles, descriptions, comments
 * and replies, each with what the model read in it — its language and its
 * labels — that Content Studio's generation imitates
 * (docs/architecture/studio-sample-library.md). Pending while its import
 * waits for review, Kept once saved; removed from the library only by
 * `excluded_at`, so a removal can be taken back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_samples', function (Blueprint $table) {
            $table->id();

            // Gone with its import; a kept sample's import is never deleted.
            $table->foreignId('studio_sample_import_id')->constrained('studio_sample_imports')->cascadeOnDelete();

            $table->enum('kind', ['title', 'description', 'comment', 'reply']);
            $table->text('text');
            // sha256 of the text lowercased with its whitespace collapsed: the
            // same writing saved twice is one sample.
            $table->char('text_hash', 64);
            // ISO 639-1, as the model read it.
            $table->string('language', 12);

            // Lists of label values (StudioSampleLabels), every one that fits.
            $table->json('intents');
            $table->json('abouts');
            $table->json('forms');
            $table->json('tones');

            $table->unsignedSmallInteger('word_count');
            $table->boolean('has_emoji');

            // The sample a reply answers, when the model found it in the same
            // piece; a reply outlives the sample it answered.
            $table->foreignId('reply_to_sample_id')->nullable()->constrained('studio_samples')->nullOnDelete();

            $table->enum('status', ['pending', 'kept']);
            // When an administrator removed it from the library; it is kept,
            // and can be restored.
            $table->dateTime('excluded_at')->nullable();

            // A number in [0, 1) drawn when the sample is written: samples are
            // picked at random by where it falls, never by ORDER BY RANDOM().
            $table->float('random_key');

            $table->timestamps();

            // What the generation and the library's filters narrow by, and the
            // random walk through them.
            $table->index(['status', 'kind', 'language', 'excluded_at']);
            $table->index('random_key');
            // An import's samples, and the same text already kept.
            $table->index(['studio_sample_import_id', 'status']);
            $table->index('text_hash');
            $table->index('reply_to_sample_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_samples');
    }
};
