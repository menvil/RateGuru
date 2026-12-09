<?php

use App\Enums\ClassificationMode;
use App\Enums\ClassificationStatus;
use App\Enums\ContentRating;
use App\Enums\ContentRatingSource;
use App\Enums\MediaStatus;
use App\Enums\MediaType;
use App\Filament\Resources\StudioPlans\Pages\EditStudioPlan;
use App\Models\MediaAsset;
use App\Models\MediaClassification;
use App\Models\StudioPlan;
use App\Models\User;
use App\Queries\Media\MediaRatingStatusQuery;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/**
 * The line in the Post step's media card saying whether the media is rated
 * SFW or NSFW, and by whom — or why not yet: read from the asset's rating and
 * the configured classifiers' answers, never asking one, the moderator's
 * buttons kept beside it.
 */
beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
});

/** An answer of the stand-in classifier of that name about the asset, at the version it says it is. */
function classifierAnswer(MediaAsset $asset, string $classifier, ClassificationStatus $status = ClassificationStatus::Succeeded, ClassificationMode $mode = ClassificationMode::Active): MediaClassification
{
    return MediaClassification::factory()->create([
        'media_asset_id' => $asset->id,
        'classifier' => $classifier,
        'model_version' => 'v1',
        'mode' => $mode,
        'status' => $status,
        'error' => $status === ClassificationStatus::Failed ? 'unreachable' : null,
    ]);
}

it('says what the media is rated and by whom, or why it is not yet', function (Closure $arrange, string $state, string $line) {
    $plan = StudioPlan::factory()->withImage()->create();
    $asset = MediaAsset::query()->findOrFail($plan->image_asset_id);
    $arrange($asset);

    expect(app(MediaRatingStatusQuery::class)->of($asset->fresh()))->toBe($state);

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->assertViewHas('shownPhoto', fn (array $shown): bool => $shown['ratingStatus'] === $state)
        ->assertSeeHtml('data-rating-status="'.$state.'"')
        ->assertSee($line)
        // The moderator's word stays to be given, or changed.
        ->assertSeeHtml('data-testid="studio-photo-rate-');
})->with([
    'no classifier on this server' => [fn () => null, 'unconfigured', 'Not checked: no classifier is configured on this server — choose by hand'],
    'a classifier still to answer' => [function (MediaAsset $asset) {
        configureClassifiers(['test.local' => [standInClassifier(name: 'local'), 'active'], 'test.cloud' => [standInClassifier(name: 'cloud'), 'active', true]]);
        classifierAnswer($asset, 'local');
    }, 'checking', 'Checking whether it is SFW…'],
    'every classifier failed' => [function (MediaAsset $asset) {
        configureClassifiers(['test.local' => [standInClassifier(name: 'local'), 'active'], 'test.cloud' => [standInClassifier(name: 'cloud'), 'active', true]]);
        classifierAnswer($asset, 'local', ClassificationStatus::Failed);
        classifierAnswer($asset, 'cloud', ClassificationStatus::Failed);
    }, 'failed', 'Not rated: the automatic check failed — choose by hand'],
    'answered by classifiers that only record' => [function (MediaAsset $asset) {
        configureClassifiers(['test.local' => [standInClassifier(name: 'local'), 'shadow']]);
        classifierAnswer($asset, 'local', mode: ClassificationMode::Shadow);
    }, 'undecided', 'Not rated: the classifiers on this server only record their answers — choose by hand'],
    'rated SFW by the classifiers' => [fn (MediaAsset $asset) => $asset->forceFill(['content_rating' => ContentRating::Sfw, 'content_rating_source' => ContentRatingSource::Auto])->save(), 'automatic', 'SFW · rated automatically'],
    'rated NSFW by the classifiers' => [fn (MediaAsset $asset) => $asset->forceFill(['content_rating' => ContentRating::Nsfw, 'content_rating_source' => ContentRatingSource::Auto])->save(), 'automatic', 'NSFW · rated automatically'],
    'rated by a moderator' => [fn (MediaAsset $asset) => $asset->forceFill(['content_rating' => ContentRating::Nsfw, 'content_rating_source' => ContentRatingSource::Moderator])->save(), 'moderator', 'NSFW · set by a moderator'],
    'a video still processed' => [function (MediaAsset $asset) {
        configureClassifiers(['test.local' => [standInClassifier(name: 'local'), 'active']]);
        $asset->forceFill(['media_type' => MediaType::Video, 'status' => MediaStatus::Processing])->save();
    }, 'waiting', 'Checked for SFW once it is processed'],
]);

it('reads itself again while a classifier is still to answer, and only then', function () {
    configureClassifiers(['test.local' => [standInClassifier(name: 'local'), 'active']]);
    $plan = StudioPlan::factory()->withImage()->create();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->assertSeeHtml('wire:poll.5s.visible="refreshPhoto"');

    classifierAnswer(MediaAsset::query()->findOrFail($plan->image_asset_id), 'local');
    MediaAsset::query()->whereKey($plan->image_asset_id)->update(['content_rating' => ContentRating::Sfw->value, 'content_rating_source' => ContentRatingSource::Auto->value]);

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->assertDontSeeHtml('wire:poll.5s.visible="refreshPhoto"')
        ->assertSee('SFW · rated automatically');
});

it('says nothing of a rating for media that could not be processed', function () {
    $plan = StudioPlan::factory()->withImage()->create();
    MediaAsset::query()->whereKey($plan->image_asset_id)->update(['media_type' => MediaType::Video->value, 'status' => MediaStatus::Failed->value]);

    expect(app(MediaRatingStatusQuery::class)->of(MediaAsset::query()->findOrFail($plan->image_asset_id)))->toBeNull();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->assertDontSeeHtml('data-testid="studio-photo-rating"');
});

it('takes only the answers at the version each classifier runs now', function () {
    configureClassifiers(['test.local' => [standInClassifier(name: 'local'), 'active']]);
    $asset = MediaAsset::factory()->create();
    classifierAnswer($asset, 'local')->forceFill(['model_version' => 'v0'])->save();

    expect(app(MediaRatingStatusQuery::class)->of($asset))->toBe('checking');
});
