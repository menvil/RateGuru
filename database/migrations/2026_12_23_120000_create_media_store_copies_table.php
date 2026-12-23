<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Each copying of the site's media to a store an administrator asked for (docs/architecture/media.md, "Moving
        // between stores"): how far it is, and what stopped it.
        Schema::create('media_store_copies', function (Blueprint $table) {
            $table->id();
            // MediaStoreProvider values: where from and where to.
            $table->string('source', 20);
            $table->string('target', 20);
            $table->unsignedInteger('files')->nullable();
            $table->unsignedInteger('copied')->default(0);
            $table->unsignedInteger('failed')->default(0);
            // The last file that would not go, and why.
            $table->text('problem')->nullable();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            // Moved on by each stretch of work, so one whose worker died is told from one still going.
            $table->dateTime('worked_at');
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();

            $table->index(['target', 'id'], 'media_store_copies_target_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_store_copies');
    }
};
