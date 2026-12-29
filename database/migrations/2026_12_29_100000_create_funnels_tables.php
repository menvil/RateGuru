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
        // The funnels of Analytics → Funnels, each a question about the
        // moments the site keeps (FunnelDefinition, as stored), so one just
        // saved reads the past too. A goal is a funnel marked as one. Kept
        // for good: deleting one only marks it, so Undo can bring it back,
        // and one archived is read but offered nowhere. The people who make
        // them are administrators, whose accounts become tombstones: both
        // references restrict.
        Schema::create('funnels', function (Blueprint $table) {
            $table->id();
            // One of the site's own goals (BuiltInGoal), that nobody changes; null of one an administrator made.
            $table->string('built_in', 24)->nullable();
            $table->string('name', 120);
            $table->json('definition');
            $table->boolean('is_goal')->default(false);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('lock_version')->default(1);
            $table->dateTime('archived_at')->nullable();
            $table->dateTime('deleted_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');

            $table->unique('built_in', 'funnels_built_in_unique');
            // The lookups each foreign key's delete check goes through.
            $table->index('created_by_user_id', 'funnels_created_by_index');
            $table->index('updated_by_user_id', 'funnels_updated_by_index');
        });

        // A funnel's history: a line a change.
        Schema::create('funnel_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('funnel_id')->constrained('funnels')->cascadeOnDelete();
            // A growing set: FunnelEventKind.
            $table->string('kind', 16);
            $table->string('summary', 300);
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->dateTime('occurred_at');

            $table->index(['funnel_id', 'id'], 'funnel_events_funnel_index');
            $table->index('actor_user_id', 'funnel_events_actor_index');
        });

        $now = CarbonImmutable::now();

        foreach (self::goals() as $key => [$name, $window, $steps, $audience]) {
            DB::table('funnels')->insert([
                'built_in' => $key,
                'name' => $name,
                'definition' => json_encode(['steps' => $steps, 'order' => 'in_order', 'window' => $window, 'audience' => (object) $audience]),
                'is_goal' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('funnel_events');
        Schema::dropIfExists('funnels');
    }

    /**
     * The site's own goals, those of the whole site from any arrival and
     * those of a game from its start: name, time, steps and who enters.
     *
     * @return array<string, array{0: string, 1: string, 2: list<array<string, int|string|bool>>, 3: array<string, bool>}>
     */
    private static function goals(): array
    {
        $landed = ['type' => 'landed'];
        $signedUp = ['type' => 'signed_up'];
        $started = ['type' => 'game_started'];

        return [
            'account' => ['Account confirmed', 'week', [$landed, ['type' => 'confirmed']], []],
            'published' => ['Published a post', 'month', [$landed, $signedUp, ['type' => 'first_post']], []],
            'returned' => ['Came back next day', 'week', [$landed, $signedUp, ['type' => 'came_back', 'from_day' => 1, 'to_day' => 1]], []],
            'new_account' => ['New account confirmed', 'week', [$landed, $signedUp, ['type' => 'confirmed']], ['new_only' => true]],
            'signed_up' => ['Signed up', 'week', [$landed, $signedUp], []],
            'post_opened' => ['Opened a post', 'visit', [$landed, ['type' => 'post_opened']], []],
            'voted' => ['Voted on a post', 'visit', [$landed, ['type' => 'voted']], []],
            'rated' => ['Rated a post', 'visit', [$landed, ['type' => 'voted', 'rating' => true]], []],
            'voted_three' => ['Voted on 3 posts', 'visit', [$landed, ['type' => 'voted', 'times' => 3]], []],
            'medal' => ['Earned a medal', 'month', [$landed, $signedUp, ['type' => 'medal_earned']], []],
            'completed' => ['Game finished', 'visit', [$started, ['type' => 'game_finished']], []],
            'shared' => ['Result shared', 'visit', [$started, ['type' => 'after_result', 'did' => 'share']], []],
            'replayed' => ['Played again', 'visit', [$started, ['type' => 'after_result', 'did' => 'replay']], []],
            // Gone on to it from the result, and a game started after that: following the button alone starts nothing. Which game it was isn't told apart.
            'next_game' => ['Next game started', 'visit', [$started, ['type' => 'after_result', 'did' => 'next_game'], $started], []],
            'feed' => ['Went to the feed', 'visit', [$started, ['type' => 'after_result', 'did' => 'feed']], []],
            'page' => ['Went to the page', 'visit', [$started, ['type' => 'after_result', 'did' => 'page']], []],
            'email' => ['Email left', 'visit', [$started, ['type' => 'game_email']], []],
        ];
    }
};
