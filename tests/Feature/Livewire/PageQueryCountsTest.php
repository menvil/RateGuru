<?php

use App\Livewire\Feed\PostDrawer;
use App\Models\Comment;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\EngagementProfile;
use App\Models\Post;
use App\Models\PostVote;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\RatingScale;
use App\Models\RatingVote;
use App\Models\User;
use App\Notifications\PostApprovedNotification;
use App\Support\Rating\RatingConfigurationManager;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * How many queries the busiest pages run, warm, on a site with what a real
 * one has: posts with pictures, comments and votes, two rating questions —
 * one with a regional scale — and a member with a level, a medal and
 * notifications (docs/architecture/performance.md, "Each thing a page reads,
 * once"). The numbers are exact: one that changes is a query a change added
 * to every view of the page, or took off it — worth a look before it is
 * written here.
 */

/** @return array{User, Post} the member who views, and a post with comments */
function seedRealisticSite(bool $engagement): array
{
    allowEngagementOnSite($engagement);

    foreach (['type', 'mood'] as $position => $key) {
        RatingOption::factory()->count(3)->for(RatingGroup::factory()->create(['key' => $key, 'sort_order' => $position]), 'group')->create();
    }

    evenRegionalScale(RatingGroup::query()->where('key', 'mood')->firstOrFail(), ['Low', 'High'], ['DE']);

    $member = User::factory()->withAvatar()->create(['username' => 'viewer', 'visit_country' => 'DE']);
    $author = User::factory()->withAvatar()->create(['username' => 'author']);
    $medal = EngagementMedal::query()->firstOrFail();
    $medal->forceFill(['status' => EngagementMedal::ACTIVE])->save();

    foreach ([$member, $author] as $user) {
        EngagementProfile::query()->create(['user_id' => $user->id, 'xp' => 800, 'level' => 4]);
        EngagementMedalAward::query()->create(['user_id' => $user->id, 'medal_id' => $medal->id, 'source' => 'rule', 'awarded_at' => now(), 'notified_at' => now()]);
    }

    foreach (range(1, 3) as $notice) {
        $member->notifications()->create(['id' => (string) Str::uuid(), 'type' => PostApprovedNotification::class, 'data' => ['message_key' => 'ui.notifications.messages.post_approved', 'message_params' => []]]);
    }

    $posts = Post::factory()->count(12)->published()->withImage()->for($author)->create();
    $type = RatingGroup::query()->where('key', 'type')->firstOrFail();

    foreach ($posts as $post) {
        Comment::factory()->count(2)->for($post)->for($member)->create();
        PostVote::factory()->for($post)->for($member)->create();
        RatingVote::factory()->for($post)->for($member)->for($type, 'group')->for($type->options()->firstOrFail(), 'option')->create();
    }

    return [$member, $posts->first()];
}

it('runs exactly the queries it ran when it was last measured', function (string $page, string $who, bool $engagement, int $queries) {
    [$member, $post] = seedRealisticSite($engagement);

    $url = ['home' => route('feed'), 'profile' => route('profile.show', 'author'), 'post' => route('posts.show', $post)][$page];

    expect(warmPageSql($url, $who === 'member' ? $member : null))->toHaveCount($queries);
})->with([
    'guest home, Engagement on' => ['home', 'guest', true, 15],
    'guest home, Engagement off' => ['home', 'guest', false, 14],
    'member home, Engagement on' => ['home', 'member', true, 19],
    'member home, Engagement off' => ['home', 'member', false, 17],
    'guest profile, Engagement on' => ['profile', 'guest', true, 14],
    'guest profile, Engagement off' => ['profile', 'guest', false, 13],
    'member profile, Engagement on' => ['profile', 'member', true, 19],
    'member profile, Engagement off' => ['profile', 'member', false, 17],
    'guest post, Engagement on' => ['post', 'guest', true, 21],
    'guest post, Engagement off' => ['post', 'guest', false, 19],
    'member post, Engagement on' => ['post', 'member', true, 27],
    'member post, Engagement off' => ['post', 'member', false, 24],
]);

/**
 * A post on a site with this many rating questions, the first with a regional scale the member sees, and the
 * member's answer to each.
 *
 * @return array{User, Post}
 */
function seedPostWithQuestions(int $questions): array
{
    $member = User::factory()->create(['visit_country' => 'DE']);
    $post = Post::factory()->published()->withImage()->create();

    foreach (range(1, $questions) as $position) {
        $group = RatingGroup::factory()->create(['key' => "question_{$position}", 'sort_order' => $position]);
        RatingOption::factory()->count(3)->for($group, 'group')->create();

        if ($position === 1) {
            evenRegionalScale($group, ['Low', 'High'], ['DE']);
        }

        RatingVote::factory()->for($post)->for($member)->for($group, 'group')->for($group->options()->firstOrFail(), 'option')->create();
    }

    return [$member, $post];
}

it('runs exactly as many queries for a post with three questions as with one', function (string $where, string $who, int $queries) {
    $counts = [];

    foreach ([1, 2, 3] as $questions) {
        RatingVote::query()->delete();
        RatingOption::query()->delete();
        RatingScale::query()->delete();
        RatingGroup::query()->delete();
        app(RatingConfigurationManager::class)->forget();
        [$member, $post] = seedPostWithQuestions($questions);
        $viewer = $who === 'member' ? $member : null;

        if ($where === 'page') {
            $counts[$questions] = count(warmPageSql(route('posts.show', $post), $viewer));

            continue;
        }

        // The panel over the feed, opening the post: measured warm, as the page is, its settings read by a first opening.
        $drawer = fn () => $viewer === null ? Livewire::test(PostDrawer::class, ['asOverlay' => true]) : Livewire::actingAs($viewer)->test(PostDrawer::class, ['asOverlay' => true]);
        $drawer()->call('setSelectedPost', $post->id);
        app(ProjectSettingsManager::class)->current();
        $drawer = $drawer();
        app(RatingConfigurationManager::class)->forget();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $drawer->call('setSelectedPost', $post->id);
        DB::disableQueryLog();
        $counts[$questions] = count(DB::getQueryLog());
    }

    expect($counts)->toBe([1 => $queries, 2 => $queries, 3 => $queries]);
})->with([
    'the post page, a guest' => ['page', 'guest', 12],
    'the post page, a member' => ['page', 'member', 16],
    'the panel, a guest' => ['panel', 'guest', 12],
    'the panel, a member' => ['panel', 'member', 15],
]);
