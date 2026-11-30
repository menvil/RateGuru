<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** CREATE INDEX CONCURRENTLY cannot run inside a transaction. */
    public $withinTransaction = false;

    /**
     * CONCURRENTLY, unless something has a transaction open around this
     * migration (the test suite's own): there it would fail, and there is no
     * one writing to wait for.
     */
    private static function concurrently(): string
    {
        return DB::transactionLevel() === 0 ? 'CONCURRENTLY ' : '';
    }

    /** @var array<string, string> each index, and the posts it holds */
    private const array INDEXES = [
        'posts_rated_sfw_published_index' => "content_rating = 'sfw'",
        'posts_not_sfw_published_index' => "content_rating <> 'sfw'",
    ];

    public function up(): void
    {
        // A feed in a content mode that narrows it (FeedContentMode) reads
        // the published posts of its ratings. On PostgreSQL each such mode has
        // an index of its own posts in the newest feed's order, so a page deep
        // into a feed where one kind is rare is not found by reading past the
        // other. Built concurrently, so posts are written to while it is
        // built. Elsewhere, one index by status, rating and date.
        if (DB::getDriverName() !== 'pgsql') {
            Schema::table('posts', function (Blueprint $table) {
                $table->index(['status', 'content_rating', 'published_at'], 'posts_content_mode_published_index');
            });

            return;
        }

        DB::statement("set lock_timeout = '5s'");

        foreach (self::INDEXES as $name => $holds) {
            // One a build cut short left behind is invalid, and would stop
            // IF NOT EXISTS from building it again.
            DB::statement('DROP INDEX '.self::concurrently()."IF EXISTS {$name}");
            DB::statement('CREATE INDEX '.self::concurrently()."{$name} ON posts (published_at DESC, created_at DESC, id DESC) WHERE status = 'published' AND {$holds}");
        }

        DB::statement('reset lock_timeout');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            Schema::table('posts', function (Blueprint $table) {
                $table->dropIndex('posts_content_mode_published_index');
            });

            return;
        }

        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement('DROP INDEX '.self::concurrently()."IF EXISTS {$name}");
        }
    }
};
