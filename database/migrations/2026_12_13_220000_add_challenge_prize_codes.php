<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A challenge's prizes given out (docs/architecture/engagement.md, "Challenges"):
 * its codes — a gift card's, as text or a link, kept encrypted — loaded ahead
 * or typed as one is given, each given once, to one member; and on each
 * member's entry, who decided their prize, when, and why one was refused.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('engagement_challenge_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('challenge_id')->constrained('engagement_challenges')->cascadeOnDelete();
            // Encrypted: whoever reads the database does not read the codes.
            $table->text('code');
            // A keyed hash of the code (EngagementChallengeCode::fingerprint()): the same code is never loaded, nor
            // given, twice.
            $table->char('fingerprint', 64)->unique();
            // The member's entry it was given to; the moment stays when the account is deleted, so it is never given twice.
            $table->foreignId('entry_id')->nullable()->unique()->constrained('engagement_challenge_entries')->nullOnDelete();
            $table->dateTime('given_at')->nullable();
            $table->timestamps();

            $table->index(['challenge_id', 'given_at']);
        });

        Schema::table('engagement_challenge_entries', function (Blueprint $table) {
            $table->dateTime('decided_at')->nullable();
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decision_reason', 500)->nullable();

            $table->index(['prize', 'completed_at']);
        });
    }

    public function down(): void
    {
        Schema::table('engagement_challenge_entries', function (Blueprint $table) {
            $table->dropIndex(['prize', 'completed_at']);
            $table->dropConstrainedForeignId('decided_by_user_id');
            $table->dropColumn(['decided_at', 'decision_reason']);
        });

        Schema::dropIfExists('engagement_challenge_codes');
    }
};
