<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** CREATE INDEX CONCURRENTLY cannot run inside a transaction. */
    public $withinTransaction = false;

    private const string INDEX = 'comments_parent_status_created_index';

    /**
     * CONCURRENTLY, unless something has a transaction open around this
     * migration (the test suite's own): there it would fail, and there is no
     * one writing to wait for.
     */
    private static function concurrently(): string
    {
        return DB::transactionLevel() === 0 ? 'CONCURRENTLY ' : '';
    }

    public function up(): void
    {
        // The visible replies of a page's threads in the order they are read in (CommentListQuery): each thread's
        // numbered by a ROW_NUMBER() window over the parent, oldest first, and counted by a window beside it. With
        // the status, time and id beside the parent the windows read their rows from the index in order, where the
        // parent's own index fetched every reply of the page's threads to filter and sort them.
        //
        // On PostgreSQL built concurrently, so comments are posted and moderated while it is built, as the release
        // before this one goes on serving them during a deploy. MariaDB builds it in place without locking writes.
        if (DB::getDriverName() !== 'pgsql') {
            Schema::table('comments', function (Blueprint $table) {
                $table->index(['parent_id', 'status', 'created_at', 'id'], self::INDEX);
            });

            return;
        }

        DB::statement("set lock_timeout = '5s'");
        // One a build cut short left behind is invalid, and would stop IF NOT EXISTS from building it again.
        DB::statement('DROP INDEX '.self::concurrently().'IF EXISTS '.self::INDEX);
        DB::statement('CREATE INDEX '.self::concurrently().self::INDEX.' ON comments (parent_id, status, created_at, id)');
        DB::statement('reset lock_timeout');
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX '.self::concurrently().'IF EXISTS '.self::INDEX);

            return;
        }

        // MySQL and MariaDB may have let the index the foreign key on parent_id made for itself go once this one
        // could serve the key; the key then needs an index of its own before this one can be dropped.
        $selfIndexing = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        $parentIndexed = collect(Schema::getIndexes('comments'))
            ->contains(fn (array $index): bool => $index['columns'] === ['parent_id']);

        Schema::table('comments', function (Blueprint $table) use ($selfIndexing, $parentIndexed) {
            if ($selfIndexing && ! $parentIndexed) {
                $table->index('parent_id', 'comments_parent_id_index');
            }

            $table->dropIndex(self::INDEX);
        });
    }
};
