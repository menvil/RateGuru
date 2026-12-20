<?php

use App\Livewire\Feed\FeedPage;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\RatingVote;
use App\Models\User;
use App\Support\Rating\RatingConfigurationManager;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Support\Facades\DB;

/*
 * What one page of the feed costs the database: the rating questions read
 * once however many cards ask for them, their answers' counts read from the
 * stored totals rather than counted from the votes, no post read again for
 * each card, nothing read for a feature that is off, and no query more for
 * each card.
 * A vote reaches only its own post's copies: the listeners each card
 * declares are named for its post.
 */

beforeEach(function () {
    foreach (['type', 'mood'] as $position => $key) {
        RatingOption::factory()->count(3)->for(RatingGroup::factory()->create(['key' => $key, 'sort_order' => $position]), 'group')->create();
    }
});

/** @return list<string> the SQL the feed's page ran, in order */
function feedPageSql(?User $viewer, int $cards): array
{
    Post::factory()->count($cards - Post::query()->count())->published()->create();

    if ($viewer !== null) {
        test()->actingAs($viewer);
    }

    // Measured warm, as most pages are drawn: the menus' and the settings' caches filled by a page before.
    test()->get('/')->assertOk();

    DB::flushQueryLog();
    DB::enableQueryLog();
    test()->get('/')->assertOk();
    DB::disableQueryLog();

    return array_map(fn (array $query): string => $query['query'], DB::getQueryLog());
}

/** @param  list<string>  $sql */
function readsOf(array $sql, string $table): int
{
    return count(array_filter($sql, fn (string $query): bool => preg_match('/^select\b.*\bfrom\W+'.$table.'\b/i', $query) === 1));
}

it('reads the rating questions once a page, however many cards and copies draw them', function (string $who) {
    $viewer = match ($who) {
        'guest' => null,
        'member' => User::factory()->create(),
        'moderator' => User::factory()->moderator()->create(),
    };

    $sql = feedPageSql($viewer, 12);

    expect(readsOf($sql, 'rating_groups'))->toBe(1)
        ->and(readsOf($sql, 'rating_options'))->toBe(1);
})->with(['guest', 'member', 'moderator']);

it('asks no more of the database for twelve cards than for one', function (string $who) {
    $viewer = match ($who) {
        'guest' => null,
        'member' => User::factory()->create(),
        'moderator' => User::factory()->moderator()->create(),
    };

    $one = count(feedPageSql($viewer, 1));
    $twelve = count(feedPageSql($viewer, 12));

    expect($twelve)->toBe($one);
})->with(['guest', 'member', 'moderator']);

it('reads every card\'s answer counts from the stored totals in one read, never counting the votes', function (string $who) {
    $viewer = $who === 'member' ? User::factory()->create() : null;
    $group = RatingGroup::query()->where('key', 'type')->firstOrFail();

    foreach (Post::factory()->count(3)->published()->create() as $post) {
        RatingVote::factory()->count(2)->for($post)->for($group, 'group')->for($group->options()->firstOrFail(), 'option')->create();
    }

    $sql = feedPageSql($viewer, 12);
    $counting = array_filter($sql, fn (string $query): bool => preg_match('/\bfrom\W+rating_votes\b/i', $query) === 1
        && preg_match('/\bcount\s*\(|\bgroup by\b/i', $query) === 1);

    // A member's own answers are still read from the votes: theirs, never a count.
    expect(readsOf($sql, 'post_rating_totals'))->toBe(1)
        ->and($counting)->toBe([])
        ->and(readsOf($sql, 'rating_votes'))->toBe($who === 'member' ? 1 : 0);
})->with(['guest', 'member']);

it('reads no saved posts while saving posts is off, and reads them once while it is on', function () {
    $member = User::factory()->create();

    expect(readsOf(feedPageSql($member, 12), 'post_saves'))->toBe(0);

    $settings = ProjectSettings::query()->find(1) ?? ProjectSettings::factory()->create();
    $settings->forceFill(['feature_flags' => [...($settings->feature_flags ?? []), 'show_saved_posts' => true]])->save();
    app(ProjectSettingsManager::class)->flush();

    expect(readsOf(feedPageSql($member, 12), 'post_saves'))->toBe(1);
});

it('names each card\'s vote listeners for its own post, never the vote of any post', function () {
    $posts = Post::factory()->count(2)->published()->create();

    $html = (string) test()->get('/')->assertOk()->getContent();
    $page = livewireDom($html);

    // A card listens for its own post's votes (card-voting.js), by the post it names and each of its questions.
    foreach ($posts as $post) {
        $card = "//*[@data-testid='post-card'][@data-post-id='{$post->id}']";

        expect($page->query($card)->item(0)?->getAttribute('x-data'))->toContain('rgCardVoting('.$post->id.')')
            ->and(collect($page->query($card.'//*[@data-card-question]'))->map(fn (DOMElement $question): string => $question->getAttribute('data-card-question'))->all())->toBe(['type', 'mood']);
    }

    expect(file_get_contents(resource_path('js/card-voting.js')))
        ->toContain('`post-voted.${postId}`')
        ->toContain('`rating-voted.${postId}.${key}`');

    // And no component on the page listens for every vote.
    expect(html_entity_decode($html))->not->toContain('"rating-voted"')
        ->not->toContain('"post-voted"');
});

it('reads the questions afresh in the same request once a question or an answer is saved or deleted', function (Closure $change, Closure $expect) {
    $manager = app(RatingConfigurationManager::class);
    $before = $manager->activeGroups();

    $change();

    expect($expect($before, $manager->activeGroups()))->toBeTrue();
})->with([
    'a question saved' => [
        fn () => RatingGroup::query()->where('key', 'type')->firstOrFail()->update(['sort_order' => 9]),
        fn ($before, $after): bool => $before->first()->key === 'type' && $after->first()->key === 'mood',
    ],
    'a question deleted' => [
        fn () => RatingGroup::query()->where('key', 'mood')->firstOrFail()->delete(),
        fn ($before, $after): bool => $before->count() === 2 && $after->pluck('key')->all() === ['type'],
    ],
    'an answer saved' => [
        fn () => RatingOption::query()->whereHas('group', fn ($group) => $group->where('key', 'type'))->firstOrFail()->update(['is_active' => false]),
        fn ($before, $after): bool => $before->firstWhere('key', 'type')->options->count() === 3 && $after->firstWhere('key', 'type')->options->count() === 2,
    ],
    'an answer deleted' => [
        fn () => RatingOption::query()->whereHas('group', fn ($group) => $group->where('key', 'type'))->firstOrFail()->delete(),
        fn ($before, $after): bool => $before->firstWhere('key', 'type')->options->count() === 3 && $after->firstWhere('key', 'type')->options->count() === 2,
    ],
]);

it('keeps the questions for the rest of the request while nothing is saved', function () {
    $manager = app(RatingConfigurationManager::class);
    $manager->activeGroups();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $manager->activeGroups();
    $manager->activeGroupByKey('type');
    DB::disableQueryLog();

    expect(DB::getQueryLog())->toBe([]);
});

it('finds a question by its key exactly, not by a key that only compares equal', function () {
    RatingOption::factory()->for(RatingGroup::factory()->create(['key' => '01', 'sort_order' => 5]), 'group')->create();

    expect(app(RatingConfigurationManager::class)->activeGroupByKey('1'))->toBeNull()
        ->and(app(RatingConfigurationManager::class)->activeGroupByKey('01')?->key)->toBe('01');
});

it('reads the questions afresh where an answer is written, past the request\'s copy', function () {
    $manager = app(RatingConfigurationManager::class);
    $manager->activeGroups();

    // Archived by an administrator in another request, after this one read the questions.
    RatingOption::query()->whereHas('group', fn ($group) => $group->where('key', 'type'))->limit(1)->update(['archived_at' => now(), 'is_active' => false]);

    expect($manager->activeGroups()->firstWhere('key', 'type')->options)->toHaveCount(3)
        ->and($manager->freshActiveGroups()->firstWhere('key', 'type')->options)->toHaveCount(2)
        ->and($manager->activeGroups()->firstWhere('key', 'type')->options)->toHaveCount(2);
});

it('names each card\'s save listener for its own post, never the save of any post', function () {
    $settings = ProjectSettings::query()->find(1) ?? ProjectSettings::factory()->create();
    $settings->forceFill(['feature_flags' => [...($settings->feature_flags ?? []), 'show_saved_posts' => true]])->save();
    app(ProjectSettingsManager::class)->flush();
    $posts = Post::factory()->count(2)->published()->create();

    $html = html_entity_decode((string) test()->actingAs(User::factory()->create())->get('/')->assertOk()->getContent());

    foreach ($posts as $post) {
        expect($html)->toContain('"saved-post-changed.'.$post->id.'"');
    }

    expect($html)->not->toContain('"saved-post-changed"');
});

it('does not draw the feed again when a post opened over it, or none, is closed', function () {
    $post = Post::factory()->published()->create();

    // Over the page (overlay mode): closing changes nothing the feed page draws.
    $settings = ProjectSettings::query()->find(1) ?? ProjectSettings::factory()->create();
    $settings->forceFill(['feature_flags' => [...($settings->feature_flags ?? []), 'post_detail_overlay_mode' => true]])->save();
    app(ProjectSettingsManager::class)->flush();

    Livewire\Livewire::test(FeedPage::class)
        ->call('selectPost', $post->id)
        ->dispatch('clear-selected-post')
        ->assertSet('selectedPostId', null)
        ->assertRenderSkipped();

    // In a column of the page: closing it takes the column away, so the page is drawn.
    $settings->forceFill(['feature_flags' => [...$settings->feature_flags, 'post_detail_overlay_mode' => false]])->save();
    app(ProjectSettingsManager::class)->flush();

    Livewire\Livewire::test(FeedPage::class)
        ->call('selectPost', $post->id)
        ->dispatch('clear-selected-post')
        ->assertSet('selectedPostId', null)
        ->assertRenderNotSkipped()
        ->assertDontSeeHtml('data-testid="post-detail-column"');
});
