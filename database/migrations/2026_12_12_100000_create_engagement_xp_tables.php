<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // XP and levels (docs/architecture/engagement.md, "XP and levels"): what each signal's fact is worth, the
        // groups whose XP a day is capped together, every XP a member was given and for which fact, each member's
        // total and level, and the ladders a total climbs.
        Schema::create('engagement_xp_groups', function (Blueprint $table) {
            $table->id();
            $table->string('key', 32)->unique();
            // The most XP a member gets from the group's facts in a day of their own; null for no cap.
            $table->unsignedInteger('daily_cap')->nullable();
            $table->timestamps();
        });

        Schema::create('engagement_xp_rules', function (Blueprint $table) {
            $table->id();
            $table->string('signal', 64)->unique();
            $table->foreignId('group_id')->constrained('engagement_xp_groups')->restrictOnDelete();
            $table->unsignedInteger('xp');
            // The facts of the signal that give XP in a day of the member's own; null for no limit.
            $table->unsignedInteger('daily_limit')->nullable();
            // Given once in an account's life.
            $table->boolean('once')->default(false);
            // What a rule of a kind of its own reads besides: a game's XP for finishing, a replay's share, a new best.
            $table->json('options')->nullable();
            $table->timestamps();
        });

        Schema::create('engagement_xp_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            // The fact it was given for, each fact looked at once; going with the fact when a decision taken back
            // deletes it.
            $table->foreignId('fact_id')->unique()->constrained('engagement_facts')->cascadeOnDelete();
            $table->string('signal', 64);
            $table->foreignId('group_id')->nullable()->constrained('engagement_xp_groups')->nullOnDelete();
            // Zero for a fact past its limit, its cap, or given once already: looked at, given nothing.
            $table->unsignedInteger('xp');
            $table->char('local_day', 10);
            $table->dateTime('created_at');

            $table->index(['user_id', 'signal', 'local_day'], 'engagement_xp_entries_user_signal_day_index');
            $table->index(['user_id', 'group_id', 'local_day'], 'engagement_xp_entries_user_group_day_index');
        });

        Schema::create('engagement_profiles', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained('users')->restrictOnDelete();
            $table->unsignedBigInteger('xp')->default(0);
            $table->unsignedSmallInteger('level')->default(1);
            $table->timestamps();
        });

        Schema::create('engagement_ladders', function (Blueprint $table) {
            $table->id();
            $table->string('key', 40)->unique();
            $table->timestamps();
        });

        Schema::create('engagement_ladder_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ladder_id')->constrained('engagement_ladders')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            // The English reference name; other languages are Translation Center's.
            $table->string('name', 40);
            $table->unsignedBigInteger('threshold');
            $table->timestamps();

            $table->unique(['ladder_id', 'position'], 'engagement_ladder_steps_ladder_position_unique');
        });

        $now = CarbonImmutable::now();
        $stamp = ['created_at' => $now, 'updated_at' => $now];

        DB::table('engagement_xp_groups')->insert([
            ['key' => 'actions', 'daily_cap' => null, ...$stamp],
            ['key' => 'games', 'daily_cap' => 300, ...$stamp],
        ]);

        $groups = DB::table('engagement_xp_groups')->pluck('id', 'key');
        $rule = fn (string $signal, string $group, int $xp, ?int $limit = null, bool $once = false, ?array $options = null): array => [
            'signal' => $signal, 'group_id' => $groups[$group], 'xp' => $xp, 'daily_limit' => $limit, 'once' => $once,
            'options' => $options === null ? null : json_encode($options), ...$stamp,
        ];

        DB::table('engagement_xp_rules')->insert([
            $rule('account.registered', 'actions', 25, once: true),
            $rule('account.email_confirmed', 'actions', 25, once: true),
            $rule('account.profile_completed', 'actions', 20, once: true),
            $rule('vote.cast', 'actions', 1, 30),
            $rule('comment.kept', 'actions', 5, 5),
            $rule('post.published', 'actions', 20, 3),
            $rule('day.active', 'actions', 10, 1),
            // A finished game: XP for finishing, and up to `xp` for the score, as a share of it.
            $rule('game.completed', 'games', 30, options: ['finished' => 10, 'best' => 10, 'replay_percent' => 25]),
            $rule('game.perfect', 'games', 15),
            $rule('duel.won', 'games', 20),
            $rule('duel.lost', 'games', 5),
        ]);

        $ladder = DB::table('engagement_ladders')->insertGetId(['key' => 'site', ...$stamp]);

        foreach ([['Newbie', 0], ['Explorer', 100], ['Enthusiast', 300], ['Connoisseur', 750], ['Expert', 1500], ['Master', 3000], ['Guru', 6000], ['Grand Guru', 12000], ['Legendary Guru', 25000], ['Supreme Guru', 50000]] as $index => [$name, $threshold]) {
            DB::table('engagement_ladder_steps')->insert(['ladder_id' => $ladder, 'position' => $index + 1, 'name' => $name, 'threshold' => $threshold, ...$stamp]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('engagement_ladder_steps');
        Schema::dropIfExists('engagement_ladders');
        Schema::dropIfExists('engagement_profiles');
        Schema::dropIfExists('engagement_xp_entries');
        Schema::dropIfExists('engagement_xp_rules');
        Schema::dropIfExists('engagement_xp_groups');
    }
};
