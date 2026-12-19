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
        // question's rows on a post deleted and written again. The foreign
        // keys restrict as rating_votes' do: a post's totals go with its
        // graph (PostGraphDeletionService), and an option with votes is
        // archived, never deleted. The keys added to posts and the rating
        // tables lock them for a moment: refused after five seconds rather
        // than queueing every vote behind a long transaction.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("set local lock_timeout = '5s'");
        }

        Schema::create('post_rating_totals', function (Blueprint $table) {
            $table->foreignId('post_id')->constrained()->restrictOnDelete();
            $table->foreignId('rating_group_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('rating_option_id');
            $table->unsignedInteger('votes');

            $table->primary(['post_id', 'rating_group_id', 'rating_option_id']);
            $table->foreign(['rating_option_id', 'rating_group_id'])
                ->references(['id', 'rating_group_id'])
                ->on('rating_options')
                ->restrictOnDelete();
            // The index the option's foreign key is checked through.
            $table->index(['rating_option_id', 'rating_group_id'], 'post_rating_totals_option_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('post_rating_totals');
    }
};
