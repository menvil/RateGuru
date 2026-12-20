<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // How many answers each option of a question has on a post
        // (PostRatingTotal): the post's rating_votes counted, written again
        // from them in the transaction of every write of an answer, and read
        // by the cards in place of counting the votes. An option nobody chose
        // has no row. Keyed by post, question and option, so the key itself
        // serves a page's posts read at once (post_id IN (…)) and one
        // question's rows on a post deleted and written again. A post's totals
        // are deleted with its graph (PostGraphDeletionService), and an option
        // with votes is archived, never deleted; the foreign keys cascade
        // besides, for the deletes that know nothing of this table. The keys added to posts and the rating
        // tables lock them for a moment: refused after five seconds rather
        // than queueing every vote behind a long transaction.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("set local lock_timeout = '5s'");
        }

        Schema::create('post_rating_totals', function (Blueprint $table) {
            // Derived rows, owned by the implementation: they go with whatever they count. A release that
            // predates them deletes a post's (or an option's) votes and then the row itself, knowing nothing of
            // these — after a rollback, and between this migration and the switch to the release that writes
            // them; a restricting key would refuse every such purge.
            $table->foreignId('post_id')->constrained()->cascadeOnDelete();
            $table->foreignId('rating_group_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('rating_option_id');
            $table->unsignedInteger('votes');

            $table->primary(['post_id', 'rating_group_id', 'rating_option_id']);
            $table->foreign(['rating_option_id', 'rating_group_id'])
                ->references(['id', 'rating_group_id'])
                ->on('rating_options')
                ->cascadeOnDelete();
            // The index the option's foreign key is checked through.
            $table->index(['rating_option_id', 'rating_group_id'], 'post_rating_totals_option_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('post_rating_totals');
    }
};
