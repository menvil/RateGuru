<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_assets', function (Blueprint $table) {
            // The file as it was uploaded, before it was normalized or transcoded: what the same file uploaded again
            // is known by. checksum_sha256 beside it is the stored file's (docs/architecture/media.md, "Fingerprints").
            $table->string('source_sha256', 64)->nullable()->after('checksum_sha256');

            $table->index('checksum_sha256', 'media_assets_checksum_index');
            $table->index('source_sha256', 'media_assets_source_index');
        });
    }

    public function down(): void
    {
        Schema::table('media_assets', function (Blueprint $table) {
            $table->dropIndex('media_assets_checksum_index');
            $table->dropIndex('media_assets_source_index');
            $table->dropColumn('source_sha256');
        });
    }
};
