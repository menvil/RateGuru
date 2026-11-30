<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A feed in one content mode (FeedContentMode) reads the published
        // posts of its ratings newest first. On PostgreSQL each mode that
        // narrows has an index of its own posts in that order, so a page deep
        // into a feed where one kind is rare is not found by reading past the
        // other. Elsewhere, one index by status, rating and date.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("set local lock_timeout = '5s'");
            DB::statement("CREATE INDEX posts_rated_sfw_published_index ON posts (published_at DESC, id DESC) WHERE status = 'published' AND content_rating = 'sfw'");
            DB::statement("CREATE INDEX posts_not_sfw_published_index ON posts (published_at DESC, id DESC) WHERE status = 'published' AND content_rating <> 'sfw'");

            return;
        }

        Schema::table('posts', function (Blueprint $table) {
            $table->index(['status', 'content_rating', 'published_at'], 'posts_content_mode_published_index');
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS posts_rated_sfw_published_index');
            DB::statement('DROP INDEX IF EXISTS posts_not_sfw_published_index');

            return;
        }

        Schema::table('posts', function (Blueprint $table) {
            $table->dropIndex('posts_content_mode_published_index');
        });
    }
};
