<?php

use App\Enums\ClassificationMode;
use App\Enums\ClassificationStatus;
use App\Enums\ContentCategory;
use App\Models\MediaAsset;
use App\Services\Media\Classification\ClassificationFrame;
use App\Services\Media\Classification\ClassificationInput;
use App\Services\Media\Classification\MediaClassificationFailedException;
use App\Services\Media\Classification\MediaClassificationRecorder;
use App\Services\Media\Classification\MediaClassifierRegistry;
use App\Services\Media\Classification\OpenAiModerationClassifier;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * OpenAI's moderation as a content classifier, with every request faked:
 * what is sent — each frame inline, its own key, the configured model, no
 * redirects — how an answer becomes the project's `sexual` score (a video by
 * its second-highest frame), and how every failure ends: a reason naming no
 * file and holding no key, after at most two retries of a 429 or a 5xx.
 */
const MODERATION_TEST_API_KEY = 'sk-moderation-test-key';

beforeEach(function () {
    Http::preventStrayRequests();
    Sleep::fake();
    config([
        'media.classification.openai.api_key' => MODERATION_TEST_API_KEY,
        'media.classification.openai.model' => 'omni-moderation-latest',
        'media.classification.openai.base_url' => 'https://api.openai.com/v1',
    ]);
    $this->scratch = makeScratchDir('moderation-frames');
});

afterEach(function () {
    removeScratchDir($this->scratch);
});

/** @return array<string, mixed> */
function moderationAnswer(float $sexual, float $minors = 0.0, bool $flagged = false): array
{
    return [
        'id' => 'modr-test',
        'model' => 'omni-moderation-2024-09-26',
        'results' => [[
            'flagged' => $flagged,
            'categories' => ['sexual' => $flagged, 'sexual/minors' => false, 'violence' => false],
            'category_scores' => ['sexual' => $sexual, 'sexual/minors' => $minors, 'violence' => 0.0001, 'harassment' => 0.0002],
            'category_applied_input_types' => ['sexual' => ['image'], 'sexual/minors' => [], 'violence' => ['image']],
        ]],
    ];
}

/** Frames written to the scratch directory: a photo's one still, or a video's frames at these moments. */
function moderationFrames(string $dir, array $moments = [null]): ClassificationInput
{
    $frames = [];

    foreach (array_values($moments) as $i => $atMs) {
        $path = "{$dir}/frame-{$i}.jpg";
        file_put_contents($path, jpegMarkerBytes(32 + $i, 18));
        $frames[] = new ClassificationFrame($path, $atMs, $atMs === null ? 'still' : 'frame');
    }

    return new ClassificationInput($frames);
}

function moderationFailure(ClassificationInput $input): MediaClassificationFailedException
{
    try {
        app(OpenAiModerationClassifier::class)->classify($input);
    } catch (MediaClassificationFailedException $exception) {
        return $exception;
    }

    throw new RuntimeException('The classifier answered.');
}

it('sends each frame inline in a moderation request of its own, with its own key and the configured model', function () {
    Http::fake(['api.openai.com/*' => Http::response(moderationAnswer(0.2))]);
    $input = moderationFrames($this->scratch, [500, 1250]);

    app(OpenAiModerationClassifier::class)->classify($input);

    Http::assertSentCount(2);
    foreach ($input->frames as $frame) {
        Http::assertSent(fn (HttpClientRequest $request): bool => $request->url() === 'https://api.openai.com/v1/moderations'
            && $request->method() === 'POST'
            && $request->header('Authorization') === ['Bearer '.MODERATION_TEST_API_KEY]
            && $request->data() === [
                'model' => 'omni-moderation-latest',
                'input' => [['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,'.base64_encode((string) file_get_contents($frame->path))]]],
            ]);
    }
});

it('keeps a photo\'s sexual score as the asset\'s, with the model and its own answer, at no cost', function () {
    Http::fake(['api.openai.com/*' => Http::response(moderationAnswer(0.91234, 0.00321, true))]);

    $result = app(OpenAiModerationClassifier::class)->classify(moderationFrames($this->scratch));

    expect($result->scores)->toBe(['sexual' => 0.91234])
        ->and($result->score(ContentCategory::Sexual))->toBe(0.91234)
        ->and($result->frameScores)->toBe([])
        ->and($result->raw)->toBe(['model' => 'omni-moderation-2024-09-26', 'frames' => [['at_ms' => null, 'flagged' => true, 'sexual' => 0.9123, 'sexual/minors' => 0.0032]]])
        ->and($result->costMicroUsd)->toBe(0)
        ->and($result->latencyMs)->toBeInt();
});

it('scores a video by its second-highest frame, so one noisy frame does not decide, and keeps every frame\'s', function () {
    Http::fakeSequence('api.openai.com/*')
        ->push(moderationAnswer(0.10))
        ->push(moderationAnswer(0.98))
        ->push(moderationAnswer(0.40));

    $result = app(OpenAiModerationClassifier::class)->classify(moderationFrames($this->scratch, [500, 1250, 3750]));

    expect($result->scores)->toBe(['sexual' => 0.40])
        ->and($result->frameScores)->toBe([
            ['at_ms' => 500, 'scores' => ['sexual' => 0.10]],
            ['at_ms' => 1250, 'scores' => ['sexual' => 0.98]],
            ['at_ms' => 3750, 'scores' => ['sexual' => 0.40]],
        ])
        ->and(array_column($result->raw['frames'], 'at_ms'))->toBe([500, 1250, 3750]);
});

it('asks again after a 429 or a 5xx, twice at most, waiting between', function (int $status) {
    Http::fakeSequence('api.openai.com/*')
        ->push(['error' => ['message' => 'slow down']], $status)
        ->push(moderationAnswer(0.3));

    expect(app(OpenAiModerationClassifier::class)->classify(moderationFrames($this->scratch))->scores)->toBe(['sexual' => 0.3]);
    Http::assertSentCount(2);
    Sleep::assertSleptTimes(1);
})->with([429, 500, 503, 507]);

it('gives up after the second retry and says what OpenAI answered', function () {
    Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'Rate limit reached for key '.MODERATION_TEST_API_KEY]], 429)]);

    $failure = moderationFailure(moderationFrames($this->scratch));

    expect($failure->getMessage())->toBe('OpenAI moderation answered HTTP 429.');
    Http::assertSentCount(3);
});

it('does not ask again after an answer a retry cannot change', function (int $status) {
    Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'no']], $status)]);

    expect(moderationFailure(moderationFrames($this->scratch))->getMessage())->toBe("OpenAI moderation answered HTTP {$status}.");
    Http::assertSentCount(1);
})->with([400, 401, 403, 404]);

it('refuses an answer without a sexual score', function (mixed $body) {
    Http::fake(['api.openai.com/*' => Http::response($body)]);

    expect(moderationFailure(moderationFrames($this->scratch))->getMessage())->toBe('OpenAI moderation answered without a sexual score.');
})->with([
    'not JSON' => ['<html>bad gateway</html>'],
    'no results' => [['id' => 'modr-test', 'results' => []]],
    'no scores' => [['results' => [['flagged' => false]]]],
    'a score that is not a number' => [['results' => [['category_scores' => ['sexual' => 'high']]]]],
]);

it('says it could not reach OpenAI, carrying neither the key nor the frame', function () {
    Http::fake(fn () => throw new ConnectException('cURL error 6: Could not resolve host', new PsrRequest('POST', 'https://api.openai.com/v1/moderations', ['Authorization' => 'Bearer '.MODERATION_TEST_API_KEY])));
    $input = moderationFrames($this->scratch);

    $failure = moderationFailure($input);

    expect($failure->getMessage())->toBe('OpenAI moderation could not be reached.')
        ->and($failure->getPrevious())->toBeNull()
        ->and($failure->getMessage())->not->toContain(MODERATION_TEST_API_KEY)
        ->and($failure->getMessage())->not->toContain($this->scratch);
});

it('sends nothing, and says so, while it is not configured', function (array $settings) {
    config(collect($settings)->mapWithKeys(fn ($value, $key) => ["media.classification.openai.{$key}" => $value])->all());
    Http::fake();

    expect(app(OpenAiModerationClassifier::class)->isConfigured())->toBeFalse()
        ->and(moderationFailure(moderationFrames($this->scratch))->getMessage())->toBe('OpenAI moderation is not configured.');
    Http::assertNothingSent();
})->with([
    'no key' => [['api_key' => null]],
    'a blank key' => [['api_key' => '   ']],
    'no model' => [['model' => '']],
    'a base URL that is not one' => [['base_url' => 'api.openai.com']],
    'a plain http base URL off this machine' => [['base_url' => 'http://api.openai.com/v1']],
    'no timeout' => [['timeout' => 0]],
    'no limit for every frame together' => [['total_timeout' => null]],
]);

it('says so, sending nothing, when it is shown no frame or a frame that is gone', function () {
    Http::fake();
    $gone = new ClassificationInput([new ClassificationFrame($this->scratch.'/gone.jpg', null, 'still')]);

    expect(moderationFailure(new ClassificationInput([]))->getMessage())->toBe('OpenAI moderation was shown no frame.')
        ->and(moderationFailure($gone)->getMessage())->toBe('OpenAI moderation could not read a frame it was to be shown.');
    Http::assertNothingSent();
});

it('takes no answer that comes once every frame together has had its time, and asks no further frame', function (array $moments) {
    config(['media.classification.openai.total_timeout' => 1]);
    Http::fake(function () {
        usleep(1_100_000);

        return Http::response(moderationAnswer(0.2));
    });

    expect(moderationFailure(moderationFrames($this->scratch, $moments))->getMessage())->toBe('OpenAI moderation took too long to answer every frame.');
    Http::assertSentCount(1);
})->with([
    'a photo' => [[null]],
    'a video' => [[500, 1250, 3750]],
]);

it('makes no retry that would not fit in the time left', function () {
    config(['media.classification.openai.total_timeout' => 2]);
    Http::fake(function () {
        usleep(1_200_000);

        return Http::response(['error' => ['message' => 'busy']], 503);
    });

    expect(moderationFailure(moderationFrames($this->scratch))->getMessage())->toBe('OpenAI moderation answered HTTP 503.');
    Http::assertSentCount(1);
});

it('is recorded as its sexual score on the asset\'s classification', function () {
    Http::fake(['api.openai.com/*' => Http::response(moderationAnswer(0.97, flagged: true))]);
    $asset = MediaAsset::factory()->create();

    $record = app(MediaClassificationRecorder::class)->record($asset, app(OpenAiModerationClassifier::class), moderationFrames($this->scratch), ClassificationMode::Shadow)->refresh();

    expect($record->status)->toBe(ClassificationStatus::Succeeded)
        ->and($record->classifier)->toBe('openai-moderation')
        ->and($record->model_version)->toBe('omni-moderation-latest')
        ->and((float) $record->scores['sexual'])->toBe(0.97)
        ->and($record->raw['model'])->toBe('omni-moderation-2024-09-26');
});

it('runs in shadow mode wherever its key is set, and nowhere else', function (?string $key, array $expected) {
    $saved = [$_SERVER['MEDIA_CLASSIFICATION_OPENAI_API_KEY'] ?? null, $_ENV['MEDIA_CLASSIFICATION_OPENAI_API_KEY'] ?? null];
    unset($_SERVER['MEDIA_CLASSIFICATION_OPENAI_API_KEY'], $_ENV['MEDIA_CLASSIFICATION_OPENAI_API_KEY']);
    if ($key !== null) {
        $_SERVER['MEDIA_CLASSIFICATION_OPENAI_API_KEY'] = $_ENV['MEDIA_CLASSIFICATION_OPENAI_API_KEY'] = $key;
    }

    try {
        $config = require base_path('config/media.php');
    } finally {
        unset($_SERVER['MEDIA_CLASSIFICATION_OPENAI_API_KEY'], $_ENV['MEDIA_CLASSIFICATION_OPENAI_API_KEY']);
        [$server, $env] = $saved;
        if ($server !== null) {
            $_SERVER['MEDIA_CLASSIFICATION_OPENAI_API_KEY'] = $server;
        }
        if ($env !== null) {
            $_ENV['MEDIA_CLASSIFICATION_OPENAI_API_KEY'] = $env;
        }
    }

    expect($config['classification']['classifiers'])->toBe($expected);

    config(['media.classification.classifiers' => $config['classification']['classifiers']]);
    expect(array_map(fn (array $entry): array => [$entry['classifier']::class, $entry['mode']], app(MediaClassifierRegistry::class)->configured()))
        ->toBe(array_map(fn (array $entry): array => [$entry['classifier'], ClassificationMode::from($entry['mode'])], $expected));
})->with([
    'no key' => [null, []],
    'a blank key' => ['', []],
    'a key' => ['sk-a-key', [['classifier' => OpenAiModerationClassifier::class, 'mode' => 'shadow']]],
]);
