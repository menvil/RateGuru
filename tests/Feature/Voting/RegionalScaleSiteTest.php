<?php

use App\Actions\Posts\CreatePostAction;
use App\Data\Posts\CreatePostData;
use App\Livewire\Rating\SizesAndUnits;
use App\Livewire\Voting\RatingVoting;
use App\Models\Post;
use App\Models\ProjectSettings;
use App\Models\RatingVote;
use App\Models\User;
use App\Queries\Feed\FeedQuery;
use App\Support\Rating\RatingConfigurationManager;
use App\Support\Rating\RatingVotingStateLoader;
use App\Support\Rating\ScaleCountryPreference;
use App\Support\Rating\SyncScaleCountryOnSignIn;
use App\Support\Rating\ViewerRatingScales;
use Illuminate\Auth\Events\Login;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cookie;
use Livewire\Livewire;

/**
 * Regional scales on the site: a visitor sees the scale of their country —
 * chosen in Sizes and units, else where they are — and answers in it; the
 * results are read in it, their own answer given elsewhere read as the
 * buttons it overlaps; and the author's answer and the feed's filter by it
 * work across scales.
 */
beforeEach(function () {
    ProjectSettings::factory()->create();
    $this->group = ratingQuestionWithOwnOptions(10);
    $this->group->update(['key' => 'size']);
    $this->europe = evenRegionalScale($this->group, ['A', 'B', 'C', 'D', 'E', 'F'], ['DE', 'FR']);
    $this->post = Post::factory()->published()->create();
});

it('shows a member from a scale’s country its buttons, takes an answer in it, and refuses one of the question’s own', function () {
    $member = User::factory()->create(['scale_country' => 'DE']);
    $this->actingAs($member);
    $e = $this->europe->currentOptions()->firstWhere('label', 'E');
    $own = $this->group->options()->ordered()->first();

    Livewire::test(RatingVoting::class, ['post' => $this->post, 'groupKey' => 'size'])
        ->assertViewHas('options', fn (Collection $options): bool => $options->pluck('label')->all() === ['A', 'B', 'C', 'D', 'E', 'F'])
        ->assertSee('Sizes and units: Germany')
        ->call('vote', $own->id)
        ->assertSet('error', __('ui.voting.option_unavailable'))
        ->call('vote', $e->id)
        ->assertSet('error', '')
        ->assertViewHas('selectedOptionId', $e->id)
        ->assertViewHas('reading', []);

    expect(RatingVote::query()->sole()->rating_option_id)->toBe($e->id);
});

it('reads the answers given in the question’s own options in the visitor’s scale, and their own answer given there as the buttons it overlaps', function () {
    $own = $this->group->options()->ordered()->get();
    RatingVote::factory()->count(3)->for($this->post)->for($this->group, 'group')->for($own[7], 'option')->create();
    $member = User::factory()->create(['scale_country' => 'FR']);
    RatingVote::factory()->for($member)->for($this->post)->for($this->group, 'group')->for($own[6], 'option')->create();
    $this->actingAs($member);

    $state = app(RatingVotingStateLoader::class)->forPosts(new Collection([$this->post]), $member, app(RatingConfigurationManager::class)->activeGroups())[$this->post->id]['size'];
    $labels = $state['options']->pluck('label', 'id');

    // Own 8 (7–8) lies inside Europe's E (6.67–8.33); own 7 (6–7) is two thirds D, a third E.
    expect(collect($state['distribution'])->mapWithKeys(fn (array $row, int $id): array => [$labels[$id] => $row['count']])->all())
        ->toBe(['A' => 0, 'B' => 0, 'C' => 0, 'D' => 1, 'E' => 3, 'F' => 0])
        ->and($state['reading'])->toBe(['D', 'E'])
        ->and($state['scale']?->is($this->europe))->toBeTrue();

    Livewire::test(RatingVoting::class, ['post' => $this->post, 'groupKey' => 'size'])
        ->assertSee('Your answer ≈ D or E');
});

it('shows the question’s own options to a visitor whose country is in no scale', function () {
    $this->actingAs(User::factory()->create(['scale_country' => 'JP']));

    Livewire::test(RatingVoting::class, ['post' => $this->post, 'groupKey' => 'size'])
        ->assertViewHas('options', fn (Collection $options): bool => $options->count() === 10)
        ->assertSee('Sizes and units: Japan');
});

it('keeps Sizes and units in the browser and on the account, Automatically following where the visitor is', function () {
    $member = User::factory()->create(['visit_country' => 'FR']);
    $this->actingAs($member);

    Livewire::test(SizesAndUnits::class)
        ->assertSet('country', '')
        ->assertSee('Automatically (France)')
        ->set('country', 'US')
        ->call('save')
        ->assertRedirect();

    expect($member->fresh()->scale_country)->toBe('US')
        ->and(collect(Cookie::getQueuedCookies())->firstWhere(fn ($cookie): bool => $cookie->getName() === ScaleCountryPreference::COOKIE)?->getValue())->toBe('US')
        ->and(app(ViewerRatingScales::class)->country($member->fresh()))->toBe('US');

    app(ScaleCountryPreference::class)->choose(null, $member);

    expect($member->fresh()->scale_country)->toBeNull()
        ->and(request()->cookie(ScaleCountryPreference::COOKIE))->toBe(ScaleCountryPreference::AUTOMATIC)
        ->and(app(ViewerRatingScales::class)->country($member->fresh()))->toBe('FR');
});

it('refuses a country that is no code of the list', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test(SizesAndUnits::class)
        ->set('country', 'ZZ')
        ->call('save')
        ->assertHasErrors('country');
});

it('brings the account’s Sizes and units to the browser it signs in on, and the browser’s to an account without one', function () {
    $member = User::factory()->create(['scale_country' => 'DE']);

    app(SyncScaleCountryOnSignIn::class)->handle(new Login('web', $member, false));

    expect(request()->cookie(ScaleCountryPreference::COOKIE))->toBe('DE');

    $other = User::factory()->create();
    request()->cookies->set(ScaleCountryPreference::COOKIE, 'FR');
    app(SyncScaleCountryOnSignIn::class)->handle(new Login('web', $other, false));

    expect($other->fresh()->scale_country)->toBe('FR');
});

it('takes the author’s answer in their scale, and the feed’s filter by an option finds an answer that reads as it', function () {
    $author = User::factory()->create(['scale_country' => 'DE']);
    $this->actingAs($author);
    $e = $this->europe->currentOptions()->firstWhere('label', 'E');
    $post = app(CreatePostAction::class)->handle($author, new CreatePostData(title: 'Measured', authorAnswerOptionIds: [$e->id]));

    expect($post->authorAnswers()->sole()->rating_option_id)->toBe($e->id);

    $post = Post::factory()->published()->create();
    $post->authorAnswers()->create(['rating_group_id' => $this->group->id, 'rating_option_id' => $e->id]);

    // E, 6.67–8.33, gives the eighth of the question's own options 0.6 and the seventh 0.2: the second just reaches a
    // fifth, the sixth gets nothing.
    $found = fn (string $key): array => app(FeedQuery::class)->query(ratingFilters: ['size' => [$key]])->pluck('id')->all();

    expect($found('own_8'))->toContain($post->id)
        ->and($found('own_7'))->toContain($post->id)
        ->and($found('own_6'))->not->toContain($post->id);
});
