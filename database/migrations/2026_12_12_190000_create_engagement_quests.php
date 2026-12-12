<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Quests (docs/architecture/engagement.md, "Quests"): what a member is asked to
 * do — tasks in the condition format medals use — on a schedule (each chosen
 * weekday, each week, between two dates, or while a personal quest's audience
 * matches them), with a reward of XP, a medal or streak freezes; and each
 * quest offered to a member and completed, once a quest's day, week, season
 * or — personal — ever. Four starter quests come as drafts for an administrator to switch on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('engagement_quests', function (Blueprint $table) {
            $table->id();
            $table->string('key', 64)->unique();
            $table->string('kind', 16);
            $table->string('name', 60);
            $table->jsonb('name_translations')->nullable();
            $table->string('status', 16)->default('draft');
            // A daily quest's weekdays, 0 Sunday to 6 Saturday.
            $table->jsonb('days')->nullable();
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            // A personal quest's audience: who it is offered to, a condition; null for everyone.
            $table->jsonb('audience')->nullable();
            $table->jsonb('tasks');
            $table->jsonb('rewards');
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->index(['status', 'kind']);
        });

        // A quest offered to a member for one of its periods, and when they completed it. A personal quest is offered
        // once its audience matches the member, and stays offered after — doing its tasks may well change who matches.
        Schema::create('engagement_quest_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('quest_id')->constrained('engagement_quests')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The quest's day, week (its Monday), season (its first day), or `once` for a personal quest.
            $table->string('period', 16);
            $table->timestamp('offered_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['quest_id', 'user_id', 'period']);
            $table->index(['user_id', 'completed_at']);
            $table->index(['quest_id', 'completed_at']);
        });

        // A quest's XP is the quest's: its fact carries it as its value, in a group of its own, never capped.
        $now = CarbonImmutable::now();
        $quests = DB::table('engagement_xp_groups')->insertGetId(['key' => 'quests', 'daily_cap' => null, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('engagement_xp_rules')->insert([
            'signal' => 'quest.completed', 'group_id' => $quests, 'xp' => 0, 'daily_limit' => null, 'once' => false,
            'options' => json_encode(['from_value' => 1]), 'created_at' => $now, 'updated_at' => $now,
        ]);

        $row = fn (string $signal, string $count, string $op, int $value, array $period): array => ['signal' => $signal, 'count' => $count, 'op' => $op, 'value' => $value, 'period' => $period];
        $starters = [
            ['daily-set', 'daily', 'Daily set', [0, 1, 2, 3, 4, 5, 6], null, [
                $row('vote.cast', 'count', 'gte', 10, ['type' => 'today']),
                $row('game.completed', 'count', 'gte', 1, ['type' => 'today']),
                $row('comment.posted', 'count', 'gte', 1, ['type' => 'today']),
            ], [['type' => 'xp', 'xp' => 50]]],
            ['weekly-set', 'weekly', 'Weekly set', null, null, [
                $row('day.active', 'distinct_days', 'gte', 5, ['type' => 'week']),
                $row('game.completed', 'count', 'gte', 10, ['type' => 'week']),
                $row('medal.earned', 'count', 'gte', 1, ['type' => 'week']),
            ], [['type' => 'xp', 'xp' => 250], ['type' => 'freezes', 'count' => 1]]],
            ['try-the-games', 'personal', 'Try the games', null, [
                $row('vote.cast', 'count', 'gte', 100, ['type' => 'all']),
                $row('game.completed', 'count', 'eq', 0, ['type' => 'all']),
            ], [
                $row('game.completed', 'first', 'gte', 1, ['type' => 'rolling', 'days' => 7]),
            ], [['type' => 'xp', 'xp' => 100]]],
            ['confirm-your-email', 'personal', 'Confirm your email', null, [
                $row('account.email_confirmed', 'first', 'eq', 0, ['type' => 'all']),
            ], [
                $row('account.email_confirmed', 'first', 'gte', 1, ['type' => 'all']),
            ], [['type' => 'xp', 'xp' => 25]]],
        ];

        foreach ($starters as $position => [$key, $kind, $name, $days, $audience, $tasks, $rewards]) {
            DB::table('engagement_quests')->insert([
                'key' => $key,
                'kind' => $kind,
                'name' => $name,
                'status' => 'draft',
                'days' => $days === null ? null : json_encode($days),
                'audience' => $audience === null ? null : json_encode(['match' => 'all', 'rows' => $audience]),
                'tasks' => json_encode(['match' => 'all', 'rows' => $tasks]),
                'rewards' => json_encode($rewards),
                'position' => $position,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('engagement_quest_offers');
        Schema::dropIfExists('engagement_quests');
        DB::table('engagement_xp_rules')->where('signal', 'quest.completed')->delete();
        DB::table('engagement_xp_groups')->where('key', 'quests')->delete();
    }
};
