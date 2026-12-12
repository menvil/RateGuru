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
        // Medals (docs/architecture/engagement.md, "Medals"): collections they belong to, the medals with their
        // condition, the steps of a tiered medal, and what each member was given — a medal is a memory, so a given
        // one is only ever taken back by hand, with a reason.
        Schema::create('engagement_collections', function (Blueprint $table) {
            $table->id();
            $table->string('key', 40)->unique();
            // The English reference name; other languages are Translation Center's.
            $table->string('name', 40);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('engagement_medals', function (Blueprint $table) {
            $table->id();
            // Never changed once given: awards and facts name the medal by it.
            $table->string('key', 40)->unique();
            $table->foreignId('collection_id')->nullable()->constrained('engagement_collections')->nullOnDelete();
            $table->string('name', 40);
            $table->string('description', 160)->nullable();
            // once, tiers or repeat.
            $table->string('type', 10);
            // A repeated medal's period: week or month.
            $table->string('repeat', 10)->nullable();
            $table->boolean('hidden')->default(false);
            $table->dateTime('available_from')->nullable();
            $table->dateTime('available_to')->nullable();
            // draft, active or archived.
            $table->string('status', 10)->default('draft');
            // Null for a medal given by hand only.
            $table->json('condition')->nullable();
            // The XP an award gives, a tier's own where it has one.
            $table->unsignedInteger('xp')->default(0);
            $table->timestamps();

            $table->index('status', 'engagement_medals_status_index');
        });

        Schema::create('engagement_medal_tiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('medal_id')->constrained('engagement_medals')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            // Takes the place of the threshold of the condition's first row of what must be true.
            $table->unsignedInteger('threshold');
            $table->unsignedInteger('xp')->nullable();
            $table->timestamps();

            $table->unique(['medal_id', 'position'], 'engagement_medal_tiers_medal_position_unique');
        });

        Schema::create('engagement_medal_awards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('medal_id')->constrained('engagement_medals')->restrictOnDelete();
            // The tier given, 0 for a medal without tiers; the period of a repeated one, empty for any other.
            $table->unsignedSmallInteger('tier')->default(0);
            $table->string('period', 10)->default('');
            // rule, history (given when the medal was switched on, for what came before) or manual.
            $table->string('source', 10);
            $table->foreignId('awarded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 500)->nullable();
            $table->dateTime('awarded_at');
            // When the member was told, alone or in a summary; null until then.
            $table->dateTime('notified_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('revoke_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'medal_id', 'tier', 'period'], 'engagement_medal_awards_user_medal_tier_period_unique');
            $table->index(['medal_id', 'revoked_at'], 'engagement_medal_awards_medal_revoked_index');
        });

        // A medal's XP is the medal's: the fact of it carries it as its value, in a group of its own — never capped,
        // nor taking from the day's actions.
        $now = CarbonImmutable::now();
        $medals = DB::table('engagement_xp_groups')->insertGetId(['key' => 'medals', 'daily_cap' => null, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('engagement_xp_rules')->insert([
            'signal' => 'medal.earned', 'group_id' => $medals, 'xp' => 0, 'daily_limit' => null, 'once' => false,
            'options' => json_encode(['from_value' => 1]), 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        DB::table('engagement_xp_rules')->where('signal', 'medal.earned')->delete();
        DB::table('engagement_xp_groups')->where('key', 'medals')->delete();
        Schema::dropIfExists('engagement_medal_awards');
        Schema::dropIfExists('engagement_medal_tiers');
        Schema::dropIfExists('engagement_medals');
        Schema::dropIfExists('engagement_collections');
    }
};
