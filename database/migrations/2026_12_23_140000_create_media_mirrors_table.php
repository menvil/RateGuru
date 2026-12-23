<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // How each copy of the site's media stands (docs/architecture/media.md, "Copies"): a row for each store that
        // holds one beside the store the site keeps its media at.
        Schema::create('media_mirrors', function (Blueprint $table) {
            $table->id();
            // A MediaStoreProvider value.
            $table->string('provider', 20)->unique('media_mirrors_provider_unique');
            // Whatever a row changed before this is there; null until it was compared whole for the first time.
            $table->dateTime('followed_until')->nullable();
            // Compared whole with the site's rows: when, and what it lacked then.
            $table->dateTime('checked_at')->nullable();
            $table->unsignedInteger('files')->default(0);
            $table->unsignedInteger('missing')->default(0);
            $table->text('problem')->nullable();
            // When it was last found to have every file, and when the administrators were told that it is long ago.
            $table->dateTime('complete_at')->nullable();
            $table->dateTime('told_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_mirrors');
    }
};
