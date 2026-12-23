<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The visible replies of a page's threads in the order they are read in (CommentListQuery): each thread's
        // numbered by a ROW_NUMBER() window over the parent, oldest first, and counted with the threads. With the
        // status, time and id beside the parent the window reads its rows from the index in order, where the
        // parent's own index fetched every reply of the page's threads to filter and sort them.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("set local lock_timeout = '5s'");
        }

        Schema::table('comments', function (Blueprint $table) {
            $table->index(['parent_id', 'status', 'created_at', 'id'], 'comments_parent_status_created_index');
        });
    }

    public function down(): void
    {
        // MySQL and MariaDB may have let the index the foreign key on parent_id made for itself go once this one
        // could serve the key; the key then needs an index of its own before this one can be dropped.
        $selfIndexing = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
        $parentIndexed = collect(Schema::getIndexes('comments'))
            ->contains(fn (array $index): bool => $index['columns'] === ['parent_id']);

        Schema::table('comments', function (Blueprint $table) use ($selfIndexing, $parentIndexed) {
            if ($selfIndexing && ! $parentIndexed) {
                $table->index('parent_id', 'comments_parent_id_index');
            }

            $table->dropIndex('comments_parent_status_created_index');
        });
    }
};
