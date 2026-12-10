<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The journal Engagement reads (docs/architecture/engagement.md): one row for each thing a member did, or
        // that happened to them, that a signal names (EngagementSignal), written once by RecordEngagementFactAction.
        // XP, medals, quests and streaks only read it. A guest's facts wait under their browser and become the
        // account's when it signs up or in from there; nothing here is deleted when the action is undone — a vote
        // taken back keeps its fact, and casting it again records no second one.
        Schema::create('engagement_facts', function (Blueprint $table) {
            $table->id();
            // Whose fact: `u:` and the id for an account, `b:` and the browser's hash for a guest's.
            $table->string('owner', 80);
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('signal', 64);
            // What it is about, so recording it again makes no second fact: `post:12`, `attempt:7:round:3`, or
            // empty for a fact a person has once.
            $table->string('subject', 120)->default('');
            $table->dateTime('occurred_at');
            // The day it happened on in the person's own time zone, Y-m-d (EngagementDay).
            $table->char('local_day', 10);
            // A number the fact carries — the points of a game — when its signal has one.
            $table->bigInteger('value')->nullable();
            // The details a condition can filter on, `filter => value` (EngagementFilter).
            $table->json('filters')->nullable();
            $table->dateTime('created_at');

            $table->unique(['owner', 'signal', 'subject'], 'engagement_facts_owner_signal_subject_unique');
            // How every condition reads a member's facts: by signal, over a run of their days.
            $table->index(['user_id', 'signal', 'local_day'], 'engagement_facts_user_signal_day_index');
            // How a guest's facts that waited too long are found: no account, and old.
            $table->index(['user_id', 'occurred_at'], 'engagement_facts_user_occurred_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('engagement_facts');
    }
};
