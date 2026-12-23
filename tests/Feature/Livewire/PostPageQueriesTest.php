<?php

use App\Actions\Rating\RefreshPostRatingTotalsAction;
use App\Enums\PostStatus;
use App\Livewire\Feed\PostDrawer;
use App\Livewire\Posts\PostShow;
use App\Livewire\Posts\PostVoting;
use App\Livewire\Voting\RatingVoting;
use App\Models\EngagementProfile;
use App\Models\Post;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\RatingVote;
use App\Models\User;
use App\Support\Rating\RatingConfigurationManager;
use App\Support\Rating\RatingVotingStateLoader;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * What a post's page costs the database: the post is read once — by the
 * route, whose copy the page draws from — and the components drawn inside it
 * are handed it rather than reading it again.
 */

it('reads the post once for its page — the route\'s read, not one more — its vote buttons included', function (string $who) {
    $post = Post::factory()->published()->withImage()->create(['upvotes_count' => 3, 'downvotes_count' => 1]);
    $viewer = $who === 'member' ? User::factory()->create() : null;

    // Any read of the post by its id: the route's, and the page's and its vote buttons' were one more each.
    $reads = array_filter(warmPageSql(route('posts.show', $post), $viewer), fn (string $query): bool => preg_match('/^select \* from [`"]posts[`"] where .*[`"]id[`"] = \?/', $query) === 1);

    expect($reads)->toHaveCount(1);
})->with(['guest', 'member']);

it('draws from the route\'s post what it drew from its own read', function () {
    allowEngagementOnSite();
    $author = User::factory()->withAvatar()->create();
    EngagementProfile::query()->create(['user_id' => $author->id, 'xp' => 800, 'level' => 4]);
    $post = Post::factory()->published()->withImage()->for($author)->create();

    $page = Livewire::test(PostShow::class, ['post' => Post::query()->withTrashed()->findOrFail($post->id)]);
    $drawn = $page->instance()->post;

    // Everything the page's own read loads is there, without being read again as the page is drawn.
    expect($drawn->relationLoaded('user'))->toBeTrue()
        ->and($drawn->relationLoaded('imageAsset'))->toBeTrue()
        ->and($drawn->imageAsset->relationLoaded('variants'))->toBeTrue()
        ->and($drawn->user->relationLoaded('avatarAsset'))->toBeTrue()
        ->and($drawn->user->avatarAsset->relationLoaded('variants'))->toBeTrue()
        ->and($drawn->user->relationLoaded('engagementProfile'))->toBeTrue()
        ->and($drawn->relationLoaded('tags'))->toBeTrue();
});

it('reads the post as it is now on a later request of the page, and finds none that is no longer public', function () {
    $post = Post::factory()->published()->create(['title' => 'Before']);
    $page = Livewire::test(PostShow::class, ['post' => $post])->assertSee('Before');

    $post->forceFill(['title' => 'After'])->save();

    // A Livewire request of the page keeps nothing of the route's post: it reads the post again.
    $page->set('deleteError', null)->assertSee('After');

    // A route copy that isn't published is not drawn from: the page reads the post, and finds none.
    $hidden = Post::factory()->published()->create();
    $routeRead = Post::query()->withTrashed()->findOrFail($hidden->id);
    $hidden->forceFill(['status' => PostStatus::Hidden])->save();
    $routeRead->status = PostStatus::Hidden;

    Livewire::test(PostShow::class, ['post' => $routeRead])->assertNotFound();
});

it('asks for the post again once a vote has changed it, and for a post that is not public', function () {
    $post = Post::factory()->published()->create(['upvotes_count' => 2]);

    $voting = Livewire::test(PostVoting::class, ['postId' => $post->id, 'post' => $post, 'variant' => 'pill'])
        ->assertViewHas('upvotes', 2);

    // Changed since: the page's copy is not used again.
    $post->forceFill(['upvotes_count' => 5])->save();

    $voting->dispatch('post-voted.'.$post->id, postId: $post->id)
        ->assertViewHas('upvotes', 5);

    // A post handed over that is not public is not taken for one.
    $draft = Post::factory()->draft()->create(['upvotes_count' => 9]);

    Livewire::test(PostVoting::class, ['postId' => $draft->id, 'post' => $draft, 'variant' => 'pill'])
        ->assertViewHas('available', false);

    // Nor is another post's: the buttons draw their own post's counts.
    $own = Post::factory()->published()->create(['upvotes_count' => 4]);
    $other = Post::factory()->published()->create(['upvotes_count' => 40]);

    Livewire::test(PostVoting::class, ['postId' => $own->id, 'post' => $other, 'variant' => 'pill'])
        ->assertViewHas('upvotes', 4);
});

/**
 * A question with its own answers and a regional scale for Germany, a post answered in both, and the answers' totals
 * stored, as votes leave them. The viewer, from Germany, sees the scale and answered in the question's own.
 *
 * @return array{Post, RatingGroup, User}
 */
function postAnsweredAcrossScales(): array
{
    $group = ratingQuestionWithOwnOptions(4);
    $group->update(['key' => 'size']);
    $europe = evenRegionalScale($group, ['A', 'B'], ['DE']);
    $post = Post::factory()->published()->create();
    $viewer = User::factory()->create(['scale_country' => 'DE']);
    $own = $group->options()->ordered()->get();

    foreach ([$own[0], $own[0], $own[1], $own[3]] as $option) {
        RatingVote::factory()->for($post)->for($group, 'group')->for($option, 'option')->create();
    }

    // Theirs given in the question's own answers, read as the scale's buttons it overlaps.
    RatingVote::factory()->for($post)->for($viewer)->for($group, 'group')->for($own[2], 'option')->create();
    RatingVote::factory()->for($post)->for($group, 'group')->for($europe->currentOptions()->first(), 'option')->create();
    app(RefreshPostRatingTotalsAction::class)->forPosts([$post->id]);
    app(RatingConfigurationManager::class)->forget();

    return [$post, app(RatingConfigurationManager::class)->activeGroupByKey('size'), $viewer];
}

/** What a question draws, as its component hands it to its view. */
function drawnQuestion(Testable $question): array
{
    return [
        'distribution' => array_map(fn (array $row): array => [$row['count'], $row['percent'], $row['label']], $question->viewData('distribution')),
        'options' => $question->viewData('options')->modelKeys(),
        'selected' => $question->viewData('selectedOptionId') === null ? null : (int) $question->viewData('selectedOptionId'),
        'reading' => $question->viewData('reading'),
        'scale' => $question->viewData('scale')?->id,
        'waiting' => $question->viewData('waiting'),
    ];
}

it('draws a question from the page\'s reading of every question as it draws it from its own', function (string $who) {
    [$post, $group, $viewer] = postAnsweredAcrossScales();
    $viewer = $who === 'member' ? $viewer : null;

    if ($viewer !== null) {
        test()->actingAs($viewer);
    }

    $states = app(RatingVotingStateLoader::class)->forPosts(new EloquentCollection([$post]), $viewer, app(RatingConfigurationManager::class)->activeGroups());

    $own = drawnQuestion(Livewire::test(RatingVoting::class, ['post' => $post, 'groupKey' => 'size', 'group' => $group]));
    $handed = drawnQuestion(Livewire::test(RatingVoting::class, ['post' => $post, 'groupKey' => 'size', 'group' => $group, 'states' => $states]));

    expect($handed)->toBe($own)
        ->and(array_sum(array_column($own['distribution'], 0)))->toBe(6)
        ->and($own['reading'])->toBe($who === 'member' ? ['B'] : []);
})->with(['guest', 'member']);

it('reads a question\'s answers anew once a vote is cast, never what the page handed', function () {
    [$post, $group, $viewer] = postAnsweredAcrossScales();
    test()->actingAs($viewer);
    $states = app(RatingVotingStateLoader::class)->forPosts(new EloquentCollection([$post]), $viewer, app(RatingConfigurationManager::class)->activeGroups());
    // What the page read, made to differ from what is stored, so a reuse of it shows.
    $states[$post->id]['size']['distribution'] = array_map(fn (array $row): array => [...$row, 'count' => 99], $states[$post->id]['size']['distribution']);

    $question = Livewire::test(RatingVoting::class, ['post' => $post, 'groupKey' => 'size', 'group' => $group, 'states' => $states]);
    expect(array_column($question->viewData('distribution'), 'count'))->each->toBe(99);

    $other = $question->viewData('options')->last();
    $question->call('vote', $other->id)->assertSet('error', '');

    expect((int) $question->viewData('selectedOptionId'))->toBe($other->id)
        ->and(array_sum(array_column($question->viewData('distribution'), 'count')))->toBe(6);
});

it('never draws a question from what was read for another post or handed without its question', function () {
    [$post, $group, $viewer] = postAnsweredAcrossScales();
    $other = Post::factory()->published()->create();
    $groups = app(RatingConfigurationManager::class)->activeGroups();
    $loader = app(RatingVotingStateLoader::class);
    $own = drawnQuestion(Livewire::test(RatingVoting::class, ['post' => $post, 'groupKey' => 'size', 'group' => $group]));

    // The other post's reading, nothing of this one's.
    $forOther = $loader->forPosts(new EloquentCollection([$other]), null, $groups);
    // This post's, but the question not handed with it: the component reads it itself.
    $forThis = $loader->forPosts(new EloquentCollection([$post]), null, $groups);
    $forThis[$post->id]['size']['distribution'] = [];

    expect(drawnQuestion(Livewire::test(RatingVoting::class, ['post' => $post, 'groupKey' => 'size', 'group' => $group, 'states' => $forOther])))->toBe($own)
        ->and(drawnQuestion(Livewire::test(RatingVoting::class, ['post' => $post, 'groupKey' => 'size', 'states' => $forThis])))->toBe($own);
});

it('reads the questions\' answers only where they are drawn anew: the page\'s first request, a post newly in the panel', function () {
    [$post] = postAnsweredAcrossScales();
    $other = Post::factory()->published()->create();
    $answerReads = function (Closure $request): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        DB::disableQueryLog();

        return readsOf(array_column(DB::getQueryLog(), 'query'), 'post_rating_totals');
    };

    $page = Livewire::test(PostShow::class, ['post' => $post]);
    $panel = Livewire::test(PostDrawer::class, ['asOverlay' => true]);

    // Handed to the questions' components for their first render, never carried in the page: not in a component's
    // snapshot, which a later request would read them back from, nor anywhere in its markup.
    $html = (string) test()->get(route('posts.show', $post))->assertOk()->getContent();
    $snapshot = pageComponentSnapshot($html, 'voting.rating-voting');

    expect(json_decode($snapshot, true)['data'])->not->toHaveKeys(['drawnStates', 'states'])
        ->and($snapshot)->not->toContain('selected_option_id')
        ->and($html)->not->toContain('drawnStates')
        ->and($html)->not->toContain('selected_option_id');

    // A later request of the page, and the panel's same post selected again, leave the questions as drawn.
    expect($answerReads(fn () => $page->set('deleteError', null)))->toBe(0)
        ->and($answerReads(fn () => $panel->call('setSelectedPost', $post->id)))->toBe(1)
        ->and($answerReads(fn () => $panel->call('setSelectedPost', $post->id)))->toBe(0)
        ->and($answerReads(fn () => $panel->call('setSelectedPost', $other->id)))->toBe(1)
        ->and($answerReads(fn () => $panel->call('closeOverlay')))->toBe(0)
        ->and($answerReads(fn () => $panel->call('setSelectedPost', $other->id)))->toBe(1);
});

it('draws each of a post\'s questions from its own share of what the page handed', function (string $who) {
    $post = Post::factory()->published()->create();
    $viewer = User::factory()->create();
    // Two questions told apart by all they draw: their answers, how the post was answered, and the viewer's answer.
    $type = RatingGroup::factory()->create(['key' => 'type', 'sort_order' => 1]);
    $mood = RatingGroup::factory()->create(['key' => 'mood', 'sort_order' => 2]);
    $types = RatingOption::factory()->count(3)->for($type, 'group')->sequence(fn ($sequence): array => ['sort_order' => $sequence->index])->create();
    $moods = RatingOption::factory()->count(4)->for($mood, 'group')->sequence(fn ($sequence): array => ['sort_order' => $sequence->index])->create();

    foreach ([[$type, $types[0], 3], [$type, $types[2], 1], [$mood, $moods[1], 2], [$mood, $moods[3], 4]] as [$group, $option, $votes]) {
        RatingVote::factory()->count($votes)->for($post)->for($group, 'group')->for($option, 'option')->create();
    }

    RatingVote::factory()->for($post)->for($viewer)->for($type, 'group')->for($types[1], 'option')->create();
    RatingVote::factory()->for($post)->for($viewer)->for($mood, 'group')->for($moods[2], 'option')->create();
    app(RefreshPostRatingTotalsAction::class)->forPosts([$post->id]);
    app(RatingConfigurationManager::class)->forget();

    $viewer = $who === 'member' ? $viewer : null;

    if ($viewer !== null) {
        test()->actingAs($viewer);
    }

    $groups = app(RatingConfigurationManager::class)->activeGroups();
    // The whole page's reading, handed to every question, as the post page and the panel hand it.
    $states = app(RatingVotingStateLoader::class)->forPosts(new EloquentCollection([$post]), $viewer, $groups);
    $drawn = [];

    foreach (['type', 'mood'] as $key) {
        $group = $groups->firstWhere('key', $key);
        $own = drawnQuestion(Livewire::test(RatingVoting::class, ['post' => $post, 'groupKey' => $key, 'group' => $group]));
        $drawn[$key] = drawnQuestion(Livewire::test(RatingVoting::class, ['post' => $post, 'groupKey' => $key, 'group' => $group, 'states' => $states]));

        expect($drawn[$key])->toBe($own);
    }

    expect($drawn['type'])->not->toBe($drawn['mood'])
        ->and($drawn['type']['options'])->toBe($types->modelKeys())
        ->and($drawn['mood']['options'])->toBe($moods->modelKeys())
        // The post's answers, the viewer's among them, whoever views it.
        ->and(array_column($drawn['type']['distribution'], 0))->toBe([3, 1, 1])
        ->and(array_column($drawn['mood']['distribution'], 0))->toBe([0, 2, 1, 4])
        ->and([$drawn['type']['selected'], $drawn['mood']['selected']])->toBe($who === 'member' ? [$types[1]->id, $moods[2]->id] : [null, null]);
})->with(['guest', 'member']);
