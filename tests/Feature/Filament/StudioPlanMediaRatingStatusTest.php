<?php

use App\Enums\ClassificationMode;
use App\Enums\ClassificationStatus;
use App\Enums\ContentRating;
use App\Enums\ContentRatingSource;
use App\Enums\MediaStatus;
use App\Enums\MediaType;
use App\Filament\Resources\StudioPlans\Pages\EditStudioPlan;
use App\Livewire\Admin\StudioPlanMediaRating;
use App\Models\MediaAsset;
use App\Models\MediaClassification;
use App\Models\StudioPlan;
use App\Models\User;
use App\Queries\Media\MediaRatingStatusQuery;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/**
 * The line in the Post step's media card saying whether the media is rated
 * SFW or NSFW, and by whom — or why not yet: read from the asset's rating and
 * the configured classifiers' answers, never asking one; read again alone,
 * never the editor, and only while a check can still be on its way; the
 * moderator's buttons kept beside it.
 */
beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
});

afterEach(function () {
    Carbon::setTestNow();
});

/** An answer of the stand-in classifier of that name about the asset, at the version it says it is. */
function classifierAnswer(MediaAsset $asset, string $classifier, ClassificationStatus $status = ClassificationStatus::Succeeded, ClassificationMode $mode = ClassificationMode::Active, array $scores = ['breast_exposed' => 0.02]): MediaClassification
{
    return MediaClassification::factory()->create([
        'media_asset_id' => $asset->id,
        'classifier' => $classifier,
        'model_version' => 'v1',
        'mode' => $mode,
        'status' => $status,
        'scores' => $scores,
        'error' => $status === ClassificationStatus::Failed ? 'unreachable' : null,
    ]);
}

/** Two active classifiers, the second asked only about what the first did not find NSFW. */
function twoClassifiers(): void
{
    configureClassifiers(['test.local' => [standInClassifier(name: 'local'), 'active'], 'test.cloud' => [standInClassifier(name: 'cloud'), 'active', true]]);
}

it('says what the media is rated and by whom, or why it is not yet', function (Closure $arrange, string $state, string $line, bool $polls) {
    $plan = StudioPlan::factory()->withImage()->create();
    $asset = MediaAsset::query()->findOrFail($plan->image_asset_id);
    $arrange($asset);

    expect(app(MediaRatingStatusQuery::class)->of($asset->fresh()))->toBe($state);

    $line = Livewire::test(StudioPlanMediaRating::class, ['mediaAssetId' => $asset->id])
        ->assertSeeHtml('data-rating-status="'.$state.'"')
        ->assertSee($line);

    expect(str_contains($line->html(), 'wire:poll.5s.visible'))->toBe($polls);

    // On the page, beside the moderator's word, which stays to be given or changed.
    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])
        ->assertSeeLivewire(StudioPlanMediaRating::class)
        ->assertSeeHtml('data-testid="studio-photo-rate-');
})->with([
    'no classifier on this server' => [fn () => null, 'unconfigured', 'Not checked: no classifier is configured on this server — choose by hand', false],
    'a classifier still to answer, just ready' => [function (MediaAsset $asset) {
        twoClassifiers();
        classifierAnswer($asset, 'local');
    }, 'checking', 'Checking whether it is SFW…', true],
    'every classifier answered, the rating they decide not set yet' => [function (MediaAsset $asset) {
        twoClassifiers();
        classifierAnswer($asset, 'local');
        classifierAnswer($asset, 'cloud', scores: ['sexual' => 0.1]);
    }, 'checking', 'Checking whether it is SFW…', true],
    'every classifier failed' => [function (MediaAsset $asset) {
        twoClassifiers();
        classifierAnswer($asset, 'local', ClassificationStatus::Failed);
        classifierAnswer($asset, 'cloud', ClassificationStatus::Failed);
    }, 'failed', 'Not rated: the automatic check failed — choose by hand', false],
    'answered by classifiers that only record' => [function (MediaAsset $asset) {
        configureClassifiers(['test.local' => [standInClassifier(name: 'local'), 'shadow']]);
        classifierAnswer($asset, 'local', mode: ClassificationMode::Shadow);
    }, 'undecided', 'Not rated: the classifiers on this server only record their answers — choose by hand', false],
    'never checked, no check running any more' => [function (MediaAsset $asset) {
        twoClassifiers();
        MediaAsset::query()->whereKey($asset->id)->update(['updated_at' => now()->subMinutes(MediaRatingStatusQuery::CHECK_MINUTES + 1)]);
    }, 'stalled', 'Not rated yet: the automatic check didn’t run — choose by hand', false],
    'answered at a model version the server runs no more' => [function (MediaAsset $asset) {
        twoClassifiers();
        classifierAnswer($asset, 'local')->forceFill(['model_version' => 'v0'])->save();
        MediaAsset::query()->whereKey($asset->id)->update(['updated_at' => now()->subHour()]);
    }, 'stalled', 'Not rated yet: the automatic check didn’t run — choose by hand', false],
    'rated SFW by the classifiers' => [fn (MediaAsset $asset) => $asset->forceFill(['content_rating' => ContentRating::Sfw, 'content_rating_source' => ContentRatingSource::Auto])->save(), 'automatic', 'SFW · rated automatically', false],
    'rated NSFW by the classifiers' => [fn (MediaAsset $asset) => $asset->forceFill(['content_rating' => ContentRating::Nsfw, 'content_rating_source' => ContentRatingSource::Auto])->save(), 'automatic', 'NSFW · rated automatically', false],
    'rated by a moderator' => [fn (MediaAsset $asset) => $asset->forceFill(['content_rating' => ContentRating::Nsfw, 'content_rating_source' => ContentRatingSource::Moderator])->save(), 'moderator', 'NSFW · set by a moderator', false],
    'a video still processed' => [function (MediaAsset $asset) {
        twoClassifiers();
        $asset->forceFill(['media_type' => MediaType::Video, 'status' => MediaStatus::Processing])->save();
    }, 'waiting', 'Checked for SFW once it is processed', false],
]);

it('reads the line alone again while a check is on its way, never the editor, and stops once it has answered', function () {
    twoClassifiers();
    $plan = StudioPlan::factory()->withImage()->create();
    $asset = MediaAsset::query()->findOrFail($plan->image_asset_id);

    // The editor itself polls nothing for it.
    expect(Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->html())->not->toContain('wire:poll.5s.visible="refreshPhoto"');

    $line = Livewire::test(StudioPlanMediaRating::class, ['mediaAssetId' => $asset->id])->assertSeeHtml('wire:poll.5s.visible');

    classifierAnswer($asset, 'local');
    classifierAnswer($asset, 'cloud', scores: ['sexual' => 0.1]);
    MediaAsset::query()->whereKey($asset->id)->update(['content_rating' => ContentRating::Sfw->value, 'content_rating_source' => ContentRatingSource::Auto->value]);

    $line->call('$refresh')->assertSee('SFW · rated automatically')->assertDontSeeHtml('wire:poll');
});

it('stops saying it is checking once no check could still be running', function () {
    twoClassifiers();
    $asset = MediaAsset::factory()->create();

    expect(app(MediaRatingStatusQuery::class)->of($asset))->toBe('checking');

    $this->travel(MediaRatingStatusQuery::CHECK_MINUTES + 1)->minutes();

    expect(app(MediaRatingStatusQuery::class)->of($asset))->toBe('stalled');
});

it('says nothing of a rating for media that could not be processed', function () {
    $plan = StudioPlan::factory()->withImage()->create();
    MediaAsset::query()->whereKey($plan->image_asset_id)->update(['media_type' => MediaType::Video->value, 'status' => MediaStatus::Failed->value]);

    expect(app(MediaRatingStatusQuery::class)->of(MediaAsset::query()->findOrFail($plan->image_asset_id)))->toBeNull();

    Livewire::test(EditStudioPlan::class, ['record' => $plan->id])->assertDontSeeLivewire(StudioPlanMediaRating::class);
});

it('is for administrators who may manage plans only', function () {
    $asset = MediaAsset::factory()->create();

    Livewire::actingAs(User::factory()->moderator()->create())
        ->test(StudioPlanMediaRating::class, ['mediaAssetId' => $asset->id])
        ->assertForbidden();
});
