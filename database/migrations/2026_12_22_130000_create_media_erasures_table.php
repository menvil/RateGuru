<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Pictures and videos an administrator erased for good (docs/architecture/media.md, "Erasing everywhere"): what
        // is left of each. No file, no name, no owner — which files to delete, until they are, and the fingerprints the
        // same file is refused by when it is uploaded again. Kept for good, and without foreign keys to what it erased:
        // it outlives the post and the asset.
        Schema::create('media_erasures', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('media_asset_id')->unique();
            // [{disk, path}, …]: every file of it, wherever the site keeps one.
            $table->json('files');
            $table->unsignedBigInteger('moderation_log_id')->nullable();
            $table->dateTime('requested_at');
            // Every file is gone from the site's own storage.
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();

            $table->index('finished_at', 'media_erasures_finished_index');
        });

        // Every fingerprint the file was ever given out by: what it was uploaded as, what it was stored as, and each of
        // its sizes — a picture saved from a page is one of those.
        Schema::create('media_erasure_fingerprints', function (Blueprint $table) {
            $table->id();
            $table->foreignId('media_erasure_id')->constrained('media_erasures')->cascadeOnDelete();
            $table->string('sha256', 64);

            $table->unique(['media_erasure_id', 'sha256'], 'media_erasure_fingerprints_unique');
            $table->index('sha256', 'media_erasure_fingerprints_sha256_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_erasure_fingerprints');
        Schema::dropIfExists('media_erasures');
    }
};
