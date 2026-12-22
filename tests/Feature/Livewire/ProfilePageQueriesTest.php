<?php

use App\Livewire\Profile\ProfilePage;
use App\Models\EngagementProfile;
use App\Models\Follow;
use App\Models\Post;
use App\Models\PostSave;
use App\Models\ProjectSettings;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\User;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * What a profile costs the database: its member is read once — the cards'
 * author is the member the page read, their avatar and level loaded once for
 * the cards and the header alike — the rating questions are read only for a
 * tab that draws cards, and both follow counts are one read.
 */

beforeEach(function () {
    RatingOption::factory()->count(3)->for(RatingGroup::factory()->create(['key' => 'type']), 'group')->create();
    $this->author = User::factory()->withAvatar()->create(['username' => 'night_owl']);
    EngagementProfile::query()->create(['user_id' => $this->author->id, 'xp' => 800, 'level' => 4]);
});

/** @param  list<string>  $sql */
function profileReadsOf(array $sql, string $table): int
{
    return count(array_filter($sql, fn (string $query): bool => preg_match('/^select\b.*?\bfrom\W+'.$table.'\b/i', $query) === 1));
}

it('reads the member once for their cards and header, their avatar and level with them', function (bool $engagement) {
    allowEngagementOnSite($engagement);
    Post::factory()->count(3)->published()->withImage()->for($this->author)->create();

    $sql = warmPageSql(route('profile.show', 'night_owl'));
    $html = (string) test()->get(route('profile.show', 'night_owl'))->getContent();

    // The member by their name (with the follow counts), and never again for the cards; their avatar's asset and
    // its copies, and the posts' pictures, each once; their level once while members see it.
    expect(profileReadsOf($sql, 'users'))->toBe(1)
        ->and(profileReadsOf($sql, 'media_assets'))->toBe(2)
        ->and(profileReadsOf($sql, 'media_variants'))->toBe(2)
        ->and(profileReadsOf($sql, 'engagement_profiles'))->toBe($engagement ? 1 : 0)
        ->and(substr_count($html, 'data-testid="post-card"'))->toBe(3)
        ->and(str_contains($html, 'Lv 4'))->toBe($engagement);
})->with(['engagement on' => true, 'engagement off' => false]);

it('draws each card by its own author, the profile\'s member', function () {
    Post::factory()->count(2)->published()->for($this->author)->create();

    $posts = Livewire::test(ProfilePage::class, ['username' => 'night_owl'])->instance()->posts;

    expect($posts->getCollection()->map(fn (Post $post): int => $post->user->id)->unique()->all())->toBe([$this->author->id])
        ->and($posts->getCollection()->every(fn (Post $post): bool => $post->user->relationLoaded('avatarAsset')))->toBeTrue();
});

it('reads the rating questions only for a tab that draws cards', function () {
    $empty = warmPageSql(route('profile.show', 'night_owl'));

    Post::factory()->published()->for($this->author)->create();
    $withPosts = warmPageSql(route('profile.show', 'night_owl'));
    $activity = warmPageSql(route('profile.show', ['username' => 'night_owl', 'tab' => 'activity']));

    expect(profileReadsOf($empty, 'rating_groups'))->toBe(0)
        ->and(profileReadsOf($activity, 'rating_groups'))->toBe(0)
        ->and(profileReadsOf($withPosts, 'rating_groups'))->toBe(1);
});

it('still draws the questions on the cards of the saved tab', function () {
    $settings = ProjectSettings::query()->find(1) ?? ProjectSettings::factory()->create();
    $settings->forceFill(['feature_flags' => [...($settings->feature_flags ?? []), 'show_saved_posts' => true]])->save();
    app(ProjectSettingsManager::class)->flush();
    $saved = Post::factory()->published()->create();
    PostSave::factory()->create(['user_id' => $this->author->id, 'post_id' => $saved->id]);

    test()->actingAs($this->author)->get(route('profile.show', ['username' => 'night_owl', 'tab' => 'saved']))
        ->assertOk()
        ->assertSee('data-card-question="type"', false);
});

it('counts both follows in one read on a later request of the page, and counts them as they are', function () {
    $page = Livewire::test(ProfilePage::class, ['username' => 'night_owl']);
    Follow::factory()->count(2)->create(['author_id' => $this->author->id]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $page->call('setTab', 'activity');
    DB::disableQueryLog();

    $counts = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $query): bool => str_contains($query, 'from "follows"'));

    expect($counts)->toHaveCount(1)
        ->and($page->instance()->stats->followersCount)->toBe(2)
        ->and($page->instance()->stats->followingCount)->toBe(0);
});
