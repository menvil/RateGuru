<?php

use App\Actions\Rating\SaveRatingScaleAction;
use App\Actions\Rating\SwitchRatingScaleAction;
use App\Actions\Rating\VoteRatingOptionAction;
use App\Actions\Settings\ApplyProjectPresetAction;
use App\Actions\Votes\CastWaitingVoteAction;
use App\Exceptions\Rating\CannotVoteForRatingOptionException;
use App\Exceptions\Settings\ProjectPresetHasContentException;
use App\Models\Post;
use App\Models\PostRatingTotal;
use App\Models\ProjectSettings;
use App\Models\RatingGroup;
use App\Models\RatingOption;
use App\Models\RatingScale;
use App\Models\RatingVote;
use App\Models\User;
use App\Queries\Votes\WaitingVotesQuery;
use App\Support\Rating\RatingConfigurationManager;
use App\Support\Rating\RatingVoteDistribution;
use App\Support\Rating\RatingVotingStateLoader;
use App\Support\Rating\ViewerRatingScales;
use App\Support\Translations\ProjectTranslationCatalog;
use App\Support\Votes\WaitingVoter;
use Illuminate\Database\Eloquent\Collection;

beforeEach(function () {
    $this->group = ratingQuestionWithOwnOptions(10);
    $this->europe = evenRegionalScale($this->group, ['A', 'B', 'C', 'D', 'E', 'F'], ['DE', 'FR']);
});

it('takes a member’s vote in a regional scale as the option pressed', function () {
    $this->post = Post::factory()->published()->create();
    $five = $this->europe->currentOptions()->firstWhere('label', 'E');

    foreach (range(1, 5) as $ignored) {
        app(VoteRatingOptionAction::class)->handle(User::factory()->create(), $this->post, $five);
    }

    expect(PostRatingTotal::query()->where('post_id', $this->post->id)->pluck('votes', 'rating_option_id')->all())->toBe([$five->id => 5]);

    // Five votes for E, 6.67–8.33, read in the question's own answers: one, three and one of the seventh to ninth.
    $own = $this->group->options()->ordered()->get();
    $distribution = app(RatingVoteDistribution::class)->forPostAndGroup($this->post, $this->group->fresh());
    $state = app(RatingVotingStateLoader::class)->forPosts(new Collection([$this->post]), null);

    expect(array_map(fn (array $row): int => $row['count'], array_values($distribution)))->toBe([0, 0, 0, 0, 0, 0, 1, 3, 1, 0])
        ->and($distribution[$own[7]->id]['percent'])->toBe(60.0)
        ->and(array_map(fn (array $row): int => $row['count'], array_values($state[$this->post->id][$this->group->key]['distribution'])))
        ->toBe([0, 0, 0, 0, 0, 0, 1, 3, 1, 0]);
});

it('refuses a vote for an option of a scale turned off, or for one archived', function () {
    $this->post = Post::factory()->published()->create();
    $option = $this->europe->currentOptions()->first();
    $archived = $this->europe->currentOptions()->last();
    $archived->update(['is_active' => false, 'archived_at' => now()]);

    expect(fn () => app(VoteRatingOptionAction::class)->handle(User::factory()->create(), $this->post, $archived))
        ->toThrow(CannotVoteForRatingOptionException::class);

    app(SwitchRatingScaleAction::class)->handle(User::factory()->admin()->create(), $this->europe, false);

    expect(fn () => app(VoteRatingOptionAction::class)->handle(User::factory()->create(), $this->post, $option))
        ->toThrow(CannotVoteForRatingOptionException::class);
});

it('keeps a guest’s answer in a regional scale waiting for the account', function () {
    turnGuestVotesOn();
    $this->post = Post::factory()->published()->create();
    $option = $this->europe->currentOptions()->first();

    expect(app(CastWaitingVoteAction::class)->onRating(WaitingVoter::guest(str_repeat('b', 64)), $this->post, $option))
        ->toBe(CastWaitingVoteAction::ANSWER_NEW);
});

it('shows a visitor the scale switched on with their country in it, else the question’s own answers', function () {
    $us = evenRegionalScale($this->group, ['S', 'M', 'L'], ['US'], 'United States');
    $group = app(RatingConfigurationManager::class)->freshActiveGroups()->firstWhere('id', $this->group->id);

    expect(ViewerRatingScales::scaleFor($group, 'FR')?->is($this->europe))->toBeTrue()
        ->and(ViewerRatingScales::scaleFor($group, 'US')?->is($us))->toBeTrue()
        ->and(ViewerRatingScales::scaleFor($group, 'JP'))->toBeNull()
        ->and(ViewerRatingScales::scaleFor($group, null))->toBeNull();

    app(SwitchRatingScaleAction::class)->handle(User::factory()->admin()->create(), $us, false);
    $group = app(RatingConfigurationManager::class)->freshActiveGroups()->firstWhere('id', $this->group->id);

    expect(ViewerRatingScales::scaleFor($group, 'US'))->toBeNull();
});

it('places a visitor whose address tells nothing in the country the account was last seen in', function () {
    $member = User::factory()->create(['visit_country' => 'de']);

    expect(app(ViewerRatingScales::class)->country($member))->toBe('DE')
        ->and(app(ViewerRatingScales::class)->country(null))->toBeNull()
        ->and(app(ViewerRatingScales::class)->country(User::factory()->create(['visit_country' => 'ZZ'])))->toBeNull();
});

it('asks for a regional option’s translation while visitors see its words, under its scale', function () {
    ProjectSettings::factory()->create();
    $letters = evenRegionalScale($this->group, ['AA', 'A'], ['JP'], 'Japan');
    $letters->update(['same_in_every_language' => true]);
    $b = $this->europe->currentOptions()->firstWhere('label', 'B');
    $own = $this->group->options()->ordered()->first();
    $units = collect(app(ProjectTranslationCatalog::class)->units())->keyBy('id');

    expect($units["rating_options:{$b->id}:label"])
        ->label->toBe("{$this->group->label} → Europe → B")
        ->usage->toContain('the Europe scale')
        ->and($units->has("rating_options:{$own->id}:label"))->toBeTrue()
        ->and($units->has("rating_options:{$letters->currentOptions()->first()->id}:label"))->toBeFalse();

    $this->group->update(['same_in_every_language' => true]);
    app(SwitchRatingScaleAction::class)->handle(User::factory()->admin()->create(), $this->europe, false);
    $units = collect(app(ProjectTranslationCatalog::class)->units())->keyBy('id');

    expect($units->has("rating_options:{$own->id}:label"))->toBeFalse()
        ->and($units->has("rating_options:{$b->id}:label"))->toBeFalse();
});

it('turns the scales off as a preset is applied, keeping their options for the votes', function () {
    ProjectSettings::factory()->create();
    $option = $this->europe->currentOptions()->first();

    app(ApplyProjectPresetAction::class)->handle('nature');

    expect(RatingScale::query()->whereKey($this->europe->id)->value('is_active'))->toBeFalse()
        ->and($option->fresh())->is_active->toBeTrue()->archived_at->toBeNull()
        ->and(RatingOption::query()->where('rating_group_id', $this->group->id)->whereNull('rating_scale_id')->whereNull('archived_at')->exists())->toBeFalse()
        ->and(RatingGroup::query()->whereKey($this->group->id)->value('is_active'))->toBeFalse();
});

it('deletes the scales of a question a preset gives answers anew, and refuses the preset once someone answered in one', function () {
    ProjectSettings::factory()->create();
    $question = ratingQuestionWithOwnOptions(3);
    $question->update(['key' => 'photographer_type']);
    $unanswered = evenRegionalScale($question, ['S', 'L'], ['JP'], 'Japan');

    app(ApplyProjectPresetAction::class)->handle('nature');

    expect(RatingScale::query()->find($unanswered->id))->toBeNull();

    $answered = evenRegionalScale($question->fresh(), ['S', 'L'], ['JP'], 'Japan');
    app(VoteRatingOptionAction::class)->handle(User::factory()->create(), Post::factory()->published()->create(), $answered->currentOptions()->first());

    expect(fn () => app(ApplyProjectPresetAction::class)->handle('nature', force: true))
        ->toThrow(ProjectPresetHasContentException::class, 'has answers in its regional scale “Japan”')
        ->and(RatingScale::query()->find($answered->id))->not->toBeNull();
});

it('tells a guest they agree with most voters by the answers read in their own scale', function () {
    turnGuestVotesOn();
    $post = Post::factory()->published()->create();
    $own = $this->group->options()->ordered()->get();
    RatingVote::factory()->count(2)->for($post)->for($this->group, 'group')->for($own[0], 'option')->create();

    // Five votes for Europe's E, 6.67–8.33: one, three and one of the question's own seventh to ninth.
    foreach (range(1, 5) as $ignored) {
        app(VoteRatingOptionAction::class)->handle(User::factory()->create(), $post, $this->europe->currentOptions()->firstWhere('label', 'E'));
    }

    app(CastWaitingVoteAction::class)->onRating(WaitingVoter::guest(str_repeat('c', 64)), $post, $own[7]);
    $match = app(WaitingVotesQuery::class)->tasteMatch('b:'.str_repeat('c', 64));

    expect([$match->agreed, $match->votes])->toBe([1, 1]);
});

it('reads a guest’s answer since archived as the option it overlaps most, counting every vote once', function () {
    turnGuestVotesOn();
    $group = ratingQuestionWithOwnOptions(3);
    $scale = evenRegionalScale($group, ['A', 'B', 'C'], ['JP'], 'Japan');
    [$a, $b, $c] = $scale->currentOptions()->all();
    $post = Post::factory()->published()->create();
    $own = $group->options()->ordered()->get();

    foreach ([0 => 2, 1 => 3, 2 => 2] as $index => $count) {
        RatingVote::factory()->count($count)->for($post)->for($group, 'group')->for($own[$index], 'option')->create();
    }

    RatingVote::factory()->for($post)->for($group, 'group')->for($b, 'option')->create();
    app(CastWaitingVoteAction::class)->onRating(WaitingVoter::guest(str_repeat('d', 64)), $post, $b);
    // B taken away (archived, as someone answered with it) and A widened over it.
    app(SaveRatingScaleAction::class)->handle(User::factory()->admin()->create(), $group->fresh(), $scale, [
        'name' => 'Japan', 'countries' => ['JP'], 'options' => [['id' => $a->id, 'label' => 'A', 'to' => 2], ['id' => $c->id, 'label' => 'C', 'to' => 3]],
    ]);
    app(RatingConfigurationManager::class)->forget();

    $match = app(WaitingVotesQuery::class)->tasteMatch('b:'.str_repeat('d', 64));

    expect([$match->agreed, $match->votes])->toBe([1, 1]);
});

it('reads a guest’s answer in its scale though its question was switched off since', function () {
    turnGuestVotesOn();
    $post = Post::factory()->published()->create();
    $own = $this->group->options()->ordered()->get();
    RatingVote::factory()->count(2)->for($post)->for($this->group, 'group')->for($own[0], 'option')->create();

    foreach (range(1, 5) as $ignored) {
        app(VoteRatingOptionAction::class)->handle(User::factory()->create(), $post, $this->europe->currentOptions()->firstWhere('label', 'E'));
    }

    app(CastWaitingVoteAction::class)->onRating(WaitingVoter::guest(str_repeat('e', 64)), $post, $own[7]);
    $this->group->update(['is_active' => false]);
    app(RatingConfigurationManager::class)->forget();

    $match = app(WaitingVotesQuery::class)->tasteMatch('b:'.str_repeat('e', 64));

    expect([$match->agreed, $match->votes])->toBe([1, 1]);
});
