<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Challenges (docs/architecture/engagement.md, "Challenges"): a campaign a
 * member joins while it takes entries — for the countries and the members it
 * is for — and has a set number of days to do its tasks in, in the condition
 * format medals use; a reward of XP or a medal for everyone who does them,
 * and a prize — a gift card's code — for the first ones, as many as the
 * challenge has, entries overbooked by a share the administrator sets, as an
 * airline sells seats. A share of the members it is for never see it: the
 * control group it is measured against.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('engagement_challenges', function (Blueprint $table) {
            $table->id();
            $table->string('key', 64)->unique();
            $table->string('name', 80);
            $table->jsonb('name_translations')->nullable();
            $table->text('description')->nullable();
            $table->jsonb('description_translations')->nullable();
            // What members accept as they join: who may take part, one prize a person, how prizes are checked.
            $table->text('rules')->nullable();
            $table->jsonb('rules_translations')->nullable();
            $table->string('status', 16)->default('draft');
            // When members may join it, and how many days each has from joining to do its tasks.
            $table->dateTime('opens_at')->nullable();
            $table->dateTime('closes_at')->nullable();
            $table->unsignedSmallInteger('days')->default(7);
            // Who it is for: everyone, members new since it opened, or members away a number of days; and countries.
            $table->jsonb('audience');
            $table->jsonb('tasks');
            // What everyone who does its tasks gets: XP, a medal.
            $table->jsonb('rewards');
            // The prize the first ones get, said to members ("A $5 Amazon gift card"), and how many there are; none
            // without a prize.
            $table->string('prize', 120)->nullable();
            $table->jsonb('prize_translations')->nullable();
            $table->unsignedInteger('prizes')->default(0);
            // How many more may join than there are prizes, a share of them: not everyone does the tasks in time.
            $table->unsignedSmallInteger('overbooking')->default(0);
            // The share of the members it is for who never see it, to measure it against.
            $table->unsignedTinyInteger('control')->default(0);
            $table->timestamps();

            $table->index(['status', 'opens_at']);
        });

        // A member a challenge was for: seen (or kept out, in its control group) from the moment it was first shown to
        // them, joined with the rules accepted, done or out of time, and the prize they were given, if any.
        Schema::create('engagement_challenge_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('challenge_id')->constrained('engagement_challenges')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('group', 8);
            $table->dateTime('seen_at');
            $table->dateTime('joined_at')->nullable();
            // When they accepted its rules and said they are 18 or older: as they joined.
            $table->dateTime('consented_at')->nullable();
            $table->dateTime('due_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('expired_at')->nullable();
            // none, review (waiting for an administrator), approved, rejected, or missed (done once the prizes ran out).
            $table->string('prize', 16)->default('none');
            $table->timestamps();

            $table->unique(['challenge_id', 'user_id']);
            $table->index(['user_id', 'joined_at']);
            $table->index(['challenge_id', 'joined_at']);
            $table->index(['challenge_id', 'prize']);
            $table->index('due_at');
        });

        // A challenge's XP is the challenge's: its fact carries it as its value, in a group of its own, never capped.
        $now = CarbonImmutable::now();
        $group = DB::table('engagement_xp_groups')->insertGetId(['key' => 'challenges', 'daily_cap' => null, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('engagement_xp_rules')->insert([
            'signal' => 'challenge.completed', 'group_id' => $group, 'xp' => 0, 'daily_limit' => null, 'once' => false,
            'options' => json_encode(['from_value' => 1]), 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        DB::table('engagement_xp_rules')->where('signal', 'challenge.completed')->delete();
        DB::table('engagement_xp_groups')->where('key', 'challenges')->delete();
        Schema::dropIfExists('engagement_challenge_entries');
        Schema::dropIfExists('engagement_challenges');
    }
};
