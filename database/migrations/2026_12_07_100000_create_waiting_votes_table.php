<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Votes that wait for an account (Settings → Guest votes): a guest's, kept by their browser,
        // and an unconfirmed account's, kept by the account. They count — become post votes and rating
        // answers — once the account may vote, and until then never touch a post's counts. A guest's are
        // deleted after the days the settings keep them (votes:purge-waiting); an account's go with it.
        Schema::create('waiting_votes', function (Blueprint $table) {
            $table->id();
            // Who the vote waits for: `b:` and the browser's hash for a guest, `u:` and the id for an account.
            $table->string('owner', 80);
            // The browser it was cast in: the hash of the visitor cookie (GameVisitorResolver).
            $table->char('browser_hash', 64);
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            // Pointers, no foreign keys: a post or an option leaves by its own rules, and a vote for one
            // that is gone is skipped when the votes count.
            $table->unsignedBigInteger('post_id');
            // `post` for a vote on the post, `rating:` and the question's id for an answer to it.
            $table->string('target', 40);
            $table->string('vote_type', 10)->nullable();
            $table->unsignedBigInteger('rating_group_id')->nullable();
            $table->unsignedBigInteger('rating_option_id')->nullable();
            $table->timestamps();

            $table->unique(['owner', 'post_id', 'target'], 'waiting_votes_owner_post_target_unique');
            $table->index(['owner', 'created_at'], 'waiting_votes_owner_created_index');
            $table->index('user_id', 'waiting_votes_user_index');
            $table->index('created_at', 'waiting_votes_created_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('waiting_votes');
    }
};
