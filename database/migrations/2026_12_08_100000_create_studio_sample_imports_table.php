<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Content Studio's sample library: one row per file — or pasted text — an
 * administrator gave it, from the moment it is queued to the moment the
 * administrator saves or discards what was read from it
 * (docs/architecture/studio-sample-library.md). The file itself waits on the
 * private disk only until it is read; its samples are `studio_samples`.
 * Never the file's content, the instructions, a key or what the provider sent
 * back beyond the samples.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_sample_imports', function (Blueprint $table) {
            $table->id();

            // Who gave it. Accounts become tombstones and are never deleted,
            // so nothing may drop the reference silently.
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();

            // The file's name as uploaded — or "Pasted text" — and its type,
            // as the browser said and the server confirmed.
            $table->string('source_name');
            $table->string('source_mime', 127);
            // Where the file waits on the private disk to be read; cleared the
            // moment it is deleted.
            $table->string('file_path')->nullable();

            // Its state, its attempt id — so a job of another attempt claims
            // nothing — and why it failed when it did. Codes are plain
            // strings, cast in the model, so a new one needs no schema change.
            $table->enum('status', ['queued', 'reading', 'review', 'saved', 'discarded', 'failed']);
            $table->uuid('attempt_id')->unique();
            $table->string('error_code', 64)->nullable();

            // The pieces it was cut into and how many of them are read; the
            // size it was cut with, so every job cuts it the same way; and the
            // part being read now — a piece (`3`), or a half of one too dense
            // to read whole (`3.1`, `3.1.0`) — the only one a job may claim.
            // Its parts are read one after another, never side by side.
            $table->unsignedInteger('pieces_total');
            $table->unsignedInteger('pieces_done')->default(0);
            $table->unsignedInteger('piece_bytes');
            $table->string('current_part', 32)->nullable();

            // The samples the model found in it, and how many the
            // administrator kept.
            $table->unsignedInteger('found_count')->default(0);
            $table->unsignedInteger('kept_count')->default(0);

            // The calls that read it: the model and request id of the last
            // one, the tokens and the time of all of them summed; null where
            // the provider reported none, never 0.
            $table->string('model', 128)->nullable();
            $table->string('request_id')->nullable();
            $table->unsignedBigInteger('input_tokens')->nullable();
            $table->unsignedBigInteger('output_tokens')->nullable();
            $table->unsignedBigInteger('total_tokens')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();

            // UTC. Datetimes rather than timestamps, so MariaDB stores the UTC
            // wall time as written. `decided_at` is when it was saved or
            // discarded.
            $table->dateTime('requested_at');
            $table->dateTime('started_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->dateTime('decided_at')->nullable();

            $table->timestamps();

            // The imports still open, newest first, and those decided lately.
            $table->index(['status', 'id']);
            $table->index('created_by_user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('studio_sample_imports');
    }
};
