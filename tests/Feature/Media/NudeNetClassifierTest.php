<?php

use App\Enums\ClassificationMode;
use App\Enums\ClassificationStatus;
use App\Enums\MediaTool;
use App\Models\MediaAsset;
use App\Services\Media\Classification\ClassificationFrame;
use App\Services\Media\Classification\ClassificationInput;
use App\Services\Media\Classification\MediaClassificationFailedException;
use App\Services\Media\Classification\MediaClassificationRecorder;
use App\Services\Media\Classification\NudeNetClassifier;
use App\Services\Media\Classification\OpenAiModerationClassifier;
use App\Services\Media\Exceptions\MediaToolInterruptedException;
use App\Services\Media\Exceptions\MediaToolTimedOutException;
use App\Services\Media\Exceptions\MediaToolUnavailableException;
use App\Services\Media\MediaToolResult;
use App\Services\Media\MediaToolRunner;

/**
 * NudeNet's 640m model as a content classifier, with its launcher stood in
 * for: how it is run (once per asset, every frame, the configured timeout),
 * how its classes become the project's categories (a video by its
 * second-highest frame), and how every failure ends: a reason naming no file.
 * What the launcher itself prints is covered by the installer's rehearsal.
 */
beforeEach(function () {
    config(['media.classification.nudenet.model' => '640m', 'media.classification.nudenet.timeout' => 180]);
});

/** A photo's still, or a video's frames at these moments — paths the stand-in runner never opens. */
function nudenetFrames(array $moments = [null]): ClassificationInput
{
    return new ClassificationInput(array_map(
        fn (?int $atMs, int $i): ClassificationFrame => new ClassificationFrame("/frames/frame-{$i}.jpg", $atMs, $atMs === null ? 'still' : 'frame'),
        $moments,
        array_keys($moments),
    ));
}

/** What the launcher prints: per frame, its classes and scores. */
function nudenetAnswer(array ...$frames): MediaToolResult
{
    return new MediaToolResult(0, json_encode(['model' => '640m', 'frames' => $frames], JSON_THROW_ON_ERROR)."\n", '');
}

function nudenetFailure(ClassificationInput $input): MediaClassificationFailedException
{
    try {
        app(NudeNetClassifier::class)->classify($input);
    } catch (MediaClassificationFailedException $exception) {
        return $exception;
    }

    throw new RuntimeException('The classifier answered.');
}

it('runs NudeNet once for an asset, with every frame and the configured timeout', function () {
    $runner = bindRecordingMediaToolRunner([nudenetAnswer([], [], [])]);

    app(NudeNetClassifier::class)->classify(nudenetFrames([500, 1250, 3750]));

    expect($runner->calls)->toBe([[
        'tool' => MediaTool::NudeNet,
        'arguments' => ['/frames/frame-0.jpg', '/frames/frame-1.jpg', '/frames/frame-2.jpg'],
        'timeout' => 180,
    ]]);
});

it('keeps a photo\'s exposed parts as the project\'s categories, the anus with the genitals, and nothing NudeNet does not see', function () {
    bindRecordingMediaToolRunner([nudenetAnswer([
        'FEMALE_BREAST_EXPOSED' => 0.8731, 'MALE_GENITALIA_EXPOSED' => 0.31, 'ANUS_EXPOSED' => 0.62,
        'BUTTOCKS_EXPOSED' => 0.4, 'FACE_FEMALE' => 0.9, 'FEMALE_BREAST_COVERED' => 0.5,
    ])]);

    $result = app(NudeNetClassifier::class)->classify(nudenetFrames());

    expect($result->scores)->toBe(['breast_exposed' => 0.8731, 'genitals_exposed' => 0.62, 'buttocks_exposed' => 0.4])
        ->and($result->frameScores)->toBe([])
        ->and($result->raw)->toBe(['model' => '640m', 'frames' => [['at_ms' => null, 'classes' => [
            'FEMALE_BREAST_EXPOSED' => 0.8731, 'MALE_GENITALIA_EXPOSED' => 0.31, 'ANUS_EXPOSED' => 0.62,
            'BUTTOCKS_EXPOSED' => 0.4, 'FACE_FEMALE' => 0.9, 'FEMALE_BREAST_COVERED' => 0.5,
        ]]]])
        ->and($result->costMicroUsd)->toBe(0)
        ->and($result->latencyMs)->toBeInt();
});

it('scores a video by its second-highest frame in each category, so one noisy frame does not decide, and keeps every frame\'s', function () {
    bindRecordingMediaToolRunner([nudenetAnswer(
        ['FEMALE_BREAST_EXPOSED' => 0.95],
        ['FEMALE_BREAST_EXPOSED' => 0.3, 'BUTTOCKS_EXPOSED' => 0.7],
        ['BUTTOCKS_EXPOSED' => 0.6],
    )]);

    $result = app(NudeNetClassifier::class)->classify(nudenetFrames([500, 1250, 3750]));

    expect($result->scores)->toBe(['breast_exposed' => 0.3, 'genitals_exposed' => 0.0, 'buttocks_exposed' => 0.6])
        ->and($result->frameScores)->toBe([
            ['at_ms' => 500, 'scores' => ['breast_exposed' => 0.95, 'genitals_exposed' => 0.0, 'buttocks_exposed' => 0.0]],
            ['at_ms' => 1250, 'scores' => ['breast_exposed' => 0.3, 'genitals_exposed' => 0.0, 'buttocks_exposed' => 0.7]],
            ['at_ms' => 3750, 'scores' => ['breast_exposed' => 0.0, 'genitals_exposed' => 0.0, 'buttocks_exposed' => 0.6]],
        ]);
});

it('keeps the frame of a video it was shown one frame of', function () {
    bindRecordingMediaToolRunner([nudenetAnswer(['FEMALE_BREAST_EXPOSED' => 0.7])]);

    $result = app(NudeNetClassifier::class)->classify(nudenetFrames([0]));

    expect($result->scores['breast_exposed'])->toBe(0.7)
        ->and($result->frameScores)->toBe([['at_ms' => 0, 'scores' => ['breast_exposed' => 0.7, 'genitals_exposed' => 0.0, 'buttocks_exposed' => 0.0]]]);
});

it('keeps a score inside 0 to 1, a number past either end at that end', function (int|float $answered, float $kept) {
    bindRecordingMediaToolRunner([nudenetAnswer(['FEMALE_BREAST_EXPOSED' => $answered])]);

    $result = app(NudeNetClassifier::class)->classify(nudenetFrames());

    expect($result->scores['breast_exposed'])->toBe($kept);
})->with([
    'below zero' => [-0.25, 0.0],
    'zero' => [0, 0.0],
    'between' => [0.42, 0.42],
    'one' => [1, 1.0],
    'above one' => [1.5, 1.0],
]);

it('says why it has no answer when NudeNet could not run, naming no file', function (Throwable $thrown, string $reason) {
    app()->instance(MediaToolRunner::class, new class($thrown) implements MediaToolRunner
    {
        public function __construct(private Throwable $thrown) {}

        public function run(MediaTool $tool, array $arguments, int $timeoutSeconds): MediaToolResult
        {
            throw $this->thrown;
        }
    });

    expect(nudenetFailure(nudenetFrames())->getMessage())->toBe($reason);
})->with([
    'not installed' => [MediaToolUnavailableException::cannotStart(MediaTool::NudeNet), 'NudeNet could not be started.'],
    'too slow' => [MediaToolTimedOutException::after(MediaTool::NudeNet, 180), 'NudeNet did not answer within 180 s.'],
    'stopped' => [MediaToolInterruptedException::bySignal(MediaTool::NudeNet), 'NudeNet was stopped before it answered.'],
]);

it('says why it has no answer when NudeNet failed, never quoting what it printed', function (MediaToolResult $run, string $reason) {
    bindRecordingMediaToolRunner([$run]);

    $failure = nudenetFailure(nudenetFrames([500, 1250]));

    expect($failure->getMessage())->toBe($reason)
        ->and($failure->getMessage())->not->toContain('/frames/');
})->with([
    'a frame it could not read' => [new MediaToolResult(2, '', "frame 2 could not be read\n"), 'NudeNet could not read a frame it was shown.'],
    'its own crash' => [new MediaToolResult(1, '', "Traceback (most recent call last):\n  File \"/frames/frame-0.jpg\"\n"), 'NudeNet failed with exit status 1.'],
    'an answer that is not JSON' => [new MediaToolResult(0, 'not json /frames/frame-0.jpg', ''), 'NudeNet answered something other than one score set per frame.'],
    'too few frames' => [nudenetAnswer([]), 'NudeNet answered something other than one score set per frame.'],
    'a frame that is not a score set' => [new MediaToolResult(0, '{"model":"640m","frames":[{}, "high"]}', ''), 'NudeNet answered something other than one score set per frame.'],
    'frames as an object keyed by number' => [new MediaToolResult(0, '{"model":"640m","frames":{"0":{},"1":{}}}', ''), 'NudeNet answered something other than one score set per frame.'],
    'a score that is not a number' => [new MediaToolResult(0, '{"model":"640m","frames":[{"FEMALE_BREAST_EXPOSED":"0.9"},{}]}', ''), 'NudeNet answered something other than one score set per frame.'],
    'a score that is nothing' => [new MediaToolResult(0, '{"model":"640m","frames":[{"FEMALE_BREAST_EXPOSED":null},{}]}', ''), 'NudeNet answered something other than one score set per frame.'],
    'a class that is not a name' => [new MediaToolResult(0, '{"model":"640m","frames":[{"0":0.9},{}]}', ''), 'NudeNet answered something other than one score set per frame.'],
    'a frame that is a list of scores' => [new MediaToolResult(0, '{"model":"640m","frames":[[0.9],{}]}', ''), 'NudeNet answered something other than one score set per frame.'],
]);

it('takes a frame that found nothing, as {} or [], for a frame with no class', function () {
    bindRecordingMediaToolRunner([new MediaToolResult(0, '{"model":"640m","frames":[{},[]]}', '')]);

    $result = app(NudeNetClassifier::class)->classify(nudenetFrames([500, 1250]));

    expect($result->scores)->toBe(['breast_exposed' => 0.0, 'genitals_exposed' => 0.0, 'buttocks_exposed' => 0.0]);
});

it('runs nothing, and says so, when it is shown no frame or is not configured', function (array $settings, ClassificationInput $input, string $reason) {
    config($settings);
    $runner = bindRecordingMediaToolRunner();

    expect(nudenetFailure($input)->getMessage())->toBe($reason)
        ->and($runner->calls)->toBe([]);
})->with([
    'no frame' => [[], new ClassificationInput([]), 'NudeNet was shown no frame.'],
    'no model' => [['media.classification.nudenet.model' => ''], nudenetFrames(), 'NudeNet is not configured.'],
    'no timeout' => [['media.classification.nudenet.timeout' => 0], nudenetFrames(), 'NudeNet is not configured.'],
]);

it('is recorded as its categories on the asset\'s classification', function () {
    bindRecordingMediaToolRunner([nudenetAnswer(['FEMALE_BREAST_EXPOSED' => 0.88, 'BUTTOCKS_EXPOSED' => 0.2])]);
    $asset = MediaAsset::factory()->create();

    $record = app(MediaClassificationRecorder::class)->record($asset, app(NudeNetClassifier::class), nudenetFrames(), ClassificationMode::Shadow)->refresh();

    expect($record->status)->toBe(ClassificationStatus::Succeeded)
        ->and($record->classifier)->toBe('nudenet')
        ->and($record->model_version)->toBe('640m')
        ->and(array_map('floatval', $record->scores))->toBe(['breast_exposed' => 0.88, 'genitals_exposed' => 0.0, 'buttocks_exposed' => 0.2]);
});

it('decides first, where its launcher is installed, and never under the test suite', function () {
    $nudenet = ['classifier' => NudeNetClassifier::class, 'mode' => 'active'];
    $cloud = ['classifier' => OpenAiModerationClassifier::class, 'mode' => 'active', 'cascade' => true];
    $key = ['MEDIA_CLASSIFICATION_OPENAI_API_KEY' => 'sk-a-key'];

    $testing = configFileWithEnvironment('media', ['MEDIA_CLASSIFICATION_OPENAI_API_KEY', 'APP_ENV'], [...$key, 'APP_ENV' => 'testing']);
    $production = configFileWithEnvironment('media', ['MEDIA_CLASSIFICATION_OPENAI_API_KEY', 'APP_ENV'], [...$key, 'APP_ENV' => 'production']);
    $installed = is_executable('/usr/local/bin/rateguru-nudenet');

    expect($testing['classification']['classifiers'])->toBe([$cloud])
        ->and($production['classification']['classifiers'])->toBe($installed ? [$nudenet, $cloud] : [$cloud])
        ->and($production['classification']['nudenet']['binary'])->toBe('/usr/local/bin/rateguru-nudenet')
        ->and(MediaTool::NudeNet->binary())->toBe(config('media.classification.nudenet.binary'));
});
