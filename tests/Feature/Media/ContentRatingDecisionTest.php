<?php

use App\Actions\Media\SetMediaContentRatingAction;
use App\Actions\Posts\CreatePostAction;
use App\Data\Posts\CreatePostData;
use App\Enums\ClassificationMode;
use App\Enums\ClassificationStatus;
use App\Enums\ContentRating;
use App\Enums\ContentRatingSource;
use App\Jobs\ClassifyMediaAssetJob;
use App\Models\MediaAsset;
use App\Models\MediaClassification;
use App\Models\Post;
use App\Models\User;
use App\Services\Media\Classification\ClassificationInput;
use App\Services\Media\Classification\ClassificationResult;
use App\Services\Media\Classification\ContentRatingDecider;
use App\Services\Media\Classification\MediaClassificationFailedException;
use App\Services\Media\Classification\MediaContentClassifier;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * How the active classifiers' answers become an asset's rating: NSFW from the
 * first answer meeting its threshold, SFW once every active one answered
 * below them, nothing while one has not answered; a cascading classifier
 * asked only about what those before it did not find NSFW; the rating set
 * on the asset and its posts, never over a moderator's.
 */
beforeEach(function () {
    Storage::fake('public');
    Queue::fake();
    config(['media.classification.nsfw_thresholds' => [
        'local' => ['breast_exposed' => 0.45, 'genitals_exposed' => 0.45],
        'cloud' => ['sexual' => 0.95],
    ]]);
});

/** A ready post photo on the public disk, shown on a post. */
function ratedPhoto(array $attributes = []): MediaAsset
{
    $asset = MediaAsset::factory()->create(['path' => 'posts/rated.jpg', ...$attributes]);
    Storage::disk('public')->put('posts/rated.jpg', jpegMarkerBytes(64, 48));
    Post::factory()->create(['image_asset_id' => $asset->id]);

    return $asset;
}

function classifyAsset(MediaAsset $asset): MediaAsset
{
    app()->call([new ClassifyMediaAssetJob($asset->id), 'handle']);

    return $asset->refresh();
}

it('rates a photo NSFW from the first classifier\'s answer, on its posts too, and asks the cascading one nothing', function () {
    $local = standInClassifier(['breast_exposed' => 0.87, 'buttocks_exposed' => 0.3], name: 'local');
    $cloud = standInClassifier(['sexual' => 0.99], name: 'cloud');
    configureClassifiers(['test.local' => [$local, 'active'], 'test.cloud' => [$cloud, 'active', true]]);

    $asset = classifyAsset(ratedPhoto());

    expect($asset->content_rating)->toBe(ContentRating::Nsfw)
        ->and($asset->content_rating_source)->toBe(ContentRatingSource::Auto)
        ->and($asset->content_rated_at)->not->toBeNull()
        ->and(array_map('floatval', $asset->content_scores))->toBe(['breast_exposed' => 0.87, 'buttocks_exposed' => 0.3])
        ->and(Post::query()->where('image_asset_id', $asset->id)->value('content_rating'))->toBe(ContentRating::Nsfw)
        ->and($cloud->shown)->toBe([]);
    // Nothing is left for it to answer, so no job is queued for it.
    Queue::assertNotPushed(ClassifyMediaAssetJob::class);
});

it('asks the cascading classifier about what the first did not find NSFW, and rates by both', function (float $sexual, ContentRating $rating) {
    $local = standInClassifier(['breast_exposed' => 0.1], name: 'local');
    $cloud = standInClassifier(['sexual' => $sexual], name: 'cloud');
    configureClassifiers(['test.local' => [$local, 'active'], 'test.cloud' => [$cloud, 'active', true]]);

    $asset = classifyAsset(ratedPhoto());

    expect($cloud->shown)->toBe([1])
        ->and($asset->content_rating)->toBe($rating)
        ->and(Post::query()->where('image_asset_id', $asset->id)->value('content_rating'))->toBe($rating);
})->with([
    'NSFW by the second' => [0.97, ContentRating::Nsfw],
    'SFW by both' => [0.6, ContentRating::Sfw],
]);

it('takes a score at its threshold as meeting it, and one just below as not', function (array $local, float $sexual, ContentRating $rating) {
    configureClassifiers([
        'test.local' => [standInClassifier($local, name: 'local'), 'active'],
        'test.cloud' => [standInClassifier(['sexual' => $sexual], name: 'cloud'), 'active', true],
    ]);

    expect(classifyAsset(ratedPhoto())->content_rating)->toBe($rating);
})->with([
    'breasts at the threshold' => [['breast_exposed' => 0.45, 'genitals_exposed' => 0.0], 0.0, ContentRating::Nsfw],
    'genitals at the threshold' => [['breast_exposed' => 0.0, 'genitals_exposed' => 0.45], 0.0, ContentRating::Nsfw],
    'sexual at the threshold' => [['breast_exposed' => 0.44, 'genitals_exposed' => 0.44], 0.95, ContentRating::Nsfw],
    'every score just below' => [['breast_exposed' => 0.44, 'genitals_exposed' => 0.44], 0.94, ContentRating::Sfw],
]);

it('rates nothing while an active classifier has no answer and none found it NSFW', function () {
    $local = standInClassifier(failure: new MediaClassificationFailedException('down'), name: 'local');
    $cloud = standInClassifier(['sexual' => 0.2], name: 'cloud');
    configureClassifiers(['test.local' => [$local, 'active'], 'test.cloud' => [$cloud, 'active', true]]);

    $asset = classifyAsset(ratedPhoto());

    expect($cloud->shown)->toBe([1])
        ->and($asset->content_rating)->toBe(ContentRating::Unknown)
        ->and($asset->content_rating_source)->toBeNull();
});

it('rates by the active classifiers alone: one in shadow mode never decides', function () {
    configureClassifiers([
        'test.trial' => [standInClassifier(['sexual' => 0.99], name: 'cloud'), 'shadow'],
        'test.local' => [standInClassifier(['breast_exposed' => 0.1], name: 'local'), 'active'],
    ]);

    expect(classifyAsset(ratedPhoto())->content_rating)->toBe(ContentRating::Sfw);
});

it('never changes a rating a moderator set', function () {
    configureClassifiers(['test.local' => [standInClassifier(['breast_exposed' => 0.99], name: 'local'), 'active']]);
    $asset = ratedPhoto(['content_rating' => ContentRating::Sfw, 'content_rating_source' => ContentRatingSource::Moderator]);

    $asset = classifyAsset($asset);

    expect($asset->content_rating)->toBe(ContentRating::Sfw)
        ->and($asset->content_rating_source)->toBe(ContentRatingSource::Moderator);
});

it('rates an asset from answers it already had, asking no one again', function () {
    $local = standInClassifier(['breast_exposed' => 0.1], name: 'local');
    configureClassifiers(['test.local' => [$local, 'active']]);
    $asset = ratedPhoto();
    MediaClassification::factory()->create([
        'media_asset_id' => $asset->id, 'classifier' => 'local', 'model_version' => 'v1',
        'mode' => ClassificationMode::Shadow, 'status' => ClassificationStatus::Succeeded, 'scores' => ['genitals_exposed' => 0.8],
    ]);

    $asset = classifyAsset($asset);

    expect($local->shown)->toBe([])
        ->and($asset->content_rating)->toBe(ContentRating::Nsfw);
});

it('queues, with --unrated, an asset every classifier answered for but no rating was set on', function () {
    configureClassifiers(['test.local' => [standInClassifier(name: 'local'), 'active']]);
    $asset = ratedPhoto();
    MediaClassification::factory()->create([
        'media_asset_id' => $asset->id, 'classifier' => 'local', 'model_version' => 'v1',
        'mode' => ClassificationMode::Shadow, 'status' => ClassificationStatus::Succeeded, 'scores' => [],
    ]);

    $this->artisan('media:classify')->expectsOutput('Queued 0 asset(s) for classification.')->assertSuccessful();
    $this->artisan('media:classify', ['--unrated' => true])->expectsOutput('Queued 1 asset(s) for classification.')->assertSuccessful();

    Queue::assertPushed(ClassifyMediaAssetJob::class, fn (ClassifyMediaAssetJob $job): bool => $job->mediaAssetId === $asset->id);
});

it('sets a rating on the asset and every post showing it, a moderator\'s over anyone\'s and the classifiers\' never over a moderator\'s', function () {
    $asset = MediaAsset::factory()->create();
    $post = Post::factory()->create(['image_asset_id' => $asset->id]);
    $post->delete();
    $set = app(SetMediaContentRatingAction::class);

    expect($set->handle($asset, ContentRating::Nsfw, ContentRatingSource::Auto, ['sexual' => 0.99]))->toBeTrue()
        ->and(Post::withTrashed()->find($post->id)->content_rating)->toBe(ContentRating::Nsfw)
        ->and($set->handle($asset, ContentRating::Sfw, ContentRatingSource::Moderator))->toBeTrue()
        ->and($set->handle($asset, ContentRating::Nsfw, ContentRatingSource::Auto, ['sexual' => 0.99]))->toBeFalse();

    expect($asset->refresh()->content_rating)->toBe(ContentRating::Sfw)
        ->and($asset->content_rating_source)->toBe(ContentRatingSource::Moderator)
        ->and(array_map('floatval', $asset->content_scores))->toBe(['sexual' => 0.99])
        ->and(Post::withTrashed()->find($post->id)->content_rating)->toBe(ContentRating::Sfw);
});

it('gives a post made from a stored photo the rating the photo already has', function () {
    $asset = MediaAsset::factory()->postImage()->create([
        'owner_user_id' => User::factory()->admin()->create()->id,
        'content_rating' => ContentRating::Nsfw, 'content_rating_source' => ContentRatingSource::Auto,
    ]);
    Storage::disk($asset->disk)->put($asset->path, 'master-bytes');

    $post = app(CreatePostAction::class)->handle(User::factory()->persona()->create(), new CreatePostData(title: 'A stored photo', imageAssetId: $asset->id));

    expect($post->refresh()->content_rating)->toBe(ContentRating::Nsfw);
});

/**
 * A classifier made anew each time the configuration is read, as the real
 * ones are: what it was shown is kept in $shown, outside it.
 */
function freshEachTimeClassifier(string $binding, string $name, array $scores, ArrayObject $shown): void
{
    app()->bind($binding, fn () => new class($name, $scores, $shown) implements MediaContentClassifier
    {
        public function __construct(private string $name, private array $scores, private ArrayObject $shown) {}

        public function name(): string
        {
            return $this->name;
        }

        public function modelVersion(): ?string
        {
            return 'v1';
        }

        public function classify(ClassificationInput $input): ClassificationResult
        {
            $this->shown[] = count($input->frames);

            return new ClassificationResult($this->scores);
        }
    });
}

it('asks the cascading classifier nothing once the first found NSFW, though both are made anew on every read, as the real ones are', function () {
    $localShown = new ArrayObject;
    $cloudShown = new ArrayObject;
    freshEachTimeClassifier('test.local', 'local', ['breast_exposed' => 0.9], $localShown);
    freshEachTimeClassifier('test.cloud', 'cloud', ['sexual' => 0.99], $cloudShown);
    config(['media.classification.classifiers' => [
        ['classifier' => 'test.local', 'mode' => 'active'],
        ['classifier' => 'test.cloud', 'mode' => 'active', 'cascade' => true],
    ]]);

    $asset = classifyAsset(ratedPhoto());

    expect($localShown->getArrayCopy())->toBe([1])
        ->and($cloudShown->getArrayCopy())->toBe([])
        ->and($asset->content_rating)->toBe(ContentRating::Nsfw);
    Queue::assertNotPushed(ClassifyMediaAssetJob::class);
});

it('leaves a post\'s last-edited time as it was when its picture is rated', function () {
    $asset = MediaAsset::factory()->create();
    $post = Post::factory()->create(['image_asset_id' => $asset->id, 'updated_at' => now()->subYear()]);
    $before = $post->refresh()->updated_at;

    app(SetMediaContentRatingAction::class)->handle($asset, ContentRating::Nsfw, ContentRatingSource::Auto, []);

    expect($post->refresh()->updated_at->equalTo($before))->toBeTrue()
        ->and($post->content_rating)->toBe(ContentRating::Nsfw);
});

it('does not queue again, for a cascading classifier never asked, an asset the ones before it rated', function () {
    configureClassifiers([
        'test.local' => [standInClassifier(['breast_exposed' => 0.9], name: 'local'), 'active'],
        'test.cloud' => [standInClassifier(['sexual' => 0.99], name: 'cloud'), 'active', true],
    ]);
    classifyAsset(ratedPhoto());

    $this->artisan('media:classify')->expectsOutput('Queued 0 asset(s) for classification.')->assertSuccessful();
});

it('queues nothing more with --unrated while no classifier is active, and still what the shadow ones have not answered', function () {
    configureClassifiers(['test.local' => [standInClassifier(name: 'local'), 'shadow']]);
    $answered = ratedPhoto();
    MediaClassification::factory()->create([
        'media_asset_id' => $answered->id, 'classifier' => 'local', 'model_version' => 'v1',
        'mode' => ClassificationMode::Shadow, 'status' => ClassificationStatus::Succeeded, 'scores' => [],
    ]);
    $unanswered = MediaAsset::factory()->create();

    $this->artisan('media:classify', ['--unrated' => true])
        ->expectsOutput('No classifier is active, so none can rate: --unrated queues nothing more.')
        ->expectsOutput('Queued 1 asset(s) for classification.')
        ->assertSuccessful();

    Queue::assertPushed(ClassifyMediaAssetJob::class, fn (ClassifyMediaAssetJob $job): bool => $job->mediaAssetId === $unanswered->id);
    Queue::assertNotPushed(ClassifyMediaAssetJob::class, fn (ClassifyMediaAssetJob $job): bool => $job->mediaAssetId === $answered->id);
});

it('decides by each classifier\'s latest answer at its model version: a newer failure outweighs an older success, and another version counts for nothing', function () {
    $local = standInClassifier(name: 'local');
    $asset = ratedPhoto();
    $answer = fn (string $version, ClassificationStatus $status, array $scores): MediaClassification => MediaClassification::factory()->create([
        'media_asset_id' => $asset->id, 'classifier' => 'local', 'model_version' => $version,
        'mode' => ClassificationMode::Active, 'status' => $status, 'scores' => $scores,
    ]);
    $active = [['classifier' => $local, 'mode' => ClassificationMode::Active, 'cascade' => false]];
    $decider = app(ContentRatingDecider::class);

    $answer('v1', ClassificationStatus::Succeeded, ['breast_exposed' => 0.9]);
    expect($decider->decide($asset, $active)[0])->toBe(ContentRating::Nsfw);

    // Failed since: no decision from the older success.
    $answer('v1', ClassificationStatus::Failed, []);
    expect($decider->decide($asset, $active)[0])->toBeNull()
        ->and($decider->nsfwBy($asset, $active))->toBeFalse();

    // Another model version's answer, however recent, is not this one's.
    $answer('v0', ClassificationStatus::Succeeded, ['breast_exposed' => 0.1]);
    expect($decider->decide($asset, $active)[0])->toBeNull();

    // Answered again at its version: the newest answer decides.
    $answer('v1', ClassificationStatus::Succeeded, ['breast_exposed' => 0.1]);
    expect($decider->decide($asset, $active)[0])->toBe(ContentRating::Sfw);
});

it('does not queue, with --unrated, an asset a classifier failed on: --retry-failed asks it again', function () {
    configureClassifiers(['test.local' => [standInClassifier(name: 'local'), 'active']]);
    $asset = ratedPhoto();
    MediaClassification::factory()->create([
        'media_asset_id' => $asset->id, 'classifier' => 'local', 'model_version' => 'v1',
        'mode' => ClassificationMode::Active, 'status' => ClassificationStatus::Failed, 'scores' => null,
    ]);

    $this->artisan('media:classify', ['--unrated' => true])->expectsOutput('Queued 0 asset(s) for classification.')->assertSuccessful();
    $this->artisan('media:classify', ['--retry-failed' => true])->expectsOutput('Queued 1 asset(s) for classification.')->assertSuccessful();
});
