<?php

use App\Models\Comment;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\EngagementProfile;
use App\Models\Post;
use App\Models\PostVote;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\RatingVote;
use App\Models\User;
use App\Notifications\PostApprovedNotification;
use Illuminate\Support\Str;

/*
 * How many queries the busiest pages run, warm, on a site with what a real
 * one has: posts with pictures, comments and votes, two rating questions —
 * one with a regional scale — and a member with a level, a medal and
 * notifications (docs/architecture/performance.md, "Each thing a page reads,
 * once"). A number that goes up is a query a change added to every view of
 * the page: worth a look before it is written here.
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

it('runs no more queries than it did when it was last measured', function (string $page, string $who, bool $engagement, int $queries) {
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
    'guest post, Engagement on' => ['post', 'guest', true, 23],
    'guest post, Engagement off' => ['post', 'guest', false, 21],
    'member post, Engagement on' => ['post', 'member', true, 30],
    'member post, Engagement off' => ['post', 'member', false, 27],
]);
