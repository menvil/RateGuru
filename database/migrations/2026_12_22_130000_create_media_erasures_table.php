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
        // same file is refused by when it is uploaded again. Kept for good, and without foreign keys: it outlives the
        // post, the asset and, applied again after an older database is restored, the database it was written in.
        Schema::create('media_erasures', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('media_asset_id')->unique();
            $table->string('checksum_sha256', 64)->nullable();
            $table->string('source_sha256', 64)->nullable();
            // [{disk, path}, …]: every file of it, wherever the site keeps one.
            $table->json('files');
            $table->unsignedBigInteger('moderation_log_id')->nullable();
            $table->dateTime('requested_at');
            // Every file is gone from the site's own storage.
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();

            $table->index('checksum_sha256', 'media_erasures_checksum_index');
            $table->index('source_sha256', 'media_erasures_source_index');
            $table->index('finished_at', 'media_erasures_finished_index');
            $table->index('requested_at', 'media_erasures_requested_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_erasures');
    }
};
