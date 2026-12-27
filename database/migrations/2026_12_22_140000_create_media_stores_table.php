<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The cloud services the site can keep its pictures and video at (docs/architecture/media.md, "Stores"), one row
        // each: where, and the keys, encrypted with the application key.
        Schema::create('media_stores', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 20)->unique();
            $table->string('endpoint');
            // What anyone may fetch, and what nobody may: a place of each service is public or closed as a whole.
            $table->string('public_bucket', 63);
            $table->string('private_bucket', 63);
            // {public: {key, secret}, private: {key, secret}}
            $table->text('credentials');
            $table->dateTime('checked_at');
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('lock_version')->default(1);
            $table->timestamps();
        });

        Schema::table('project_settings', function (Blueprint $table) {
            // Where the site keeps its media: a MediaStoreProvider. Null: on this server's disks under their own names,
            // as before there were stores. A column of its own, so that applying a preset never resets it.
            $table->string('media_store', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('project_settings', function (Blueprint $table) {
            $table->dropColumn('media_store');
        });

        Schema::dropIfExists('media_stores');
    }
};
