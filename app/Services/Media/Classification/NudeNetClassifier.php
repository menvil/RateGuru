<?php

namespace App\Services\Media\Classification;

use App\Enums\ContentCategory;
use App\Enums\MediaTool;
use App\Services\Media\Exceptions\MediaToolInterruptedException;
use App\Services\Media\Exceptions\MediaToolTimedOutException;
use App\Services\Media\Exceptions\MediaToolUnavailableException;
use App\Services\Media\MediaToolRunner;
use JsonException;
use stdClass;

/**
 * NudeNet's 640m model on the host, through its launcher (rateguru-nudenet,
 * which install-bootstrap-runtime installs): every frame of one asset in a
 * single run, answered as the highest score of each body-part class NudeNet
 * found in each frame.
 *
 * It names exposed parts, which is the project's line: breasts, genitals
 * (the anus with them) and buttocks are kept as breast_exposed,
 * genitals_exposed and buttocks_exposed, the last of them SFW. It sees no
 * sexual activity and no sex toys, so it scores neither. On the project's
 * labelled set it caught 95% of NSFW at 0.2, flagging 4% of SFW, and left
 * lingerie and swimwear alone where general models did not.
 *
 * A video's score in each category is its second-highest frame's, so of two
 * frames or more one noisy frame never decides; a video of one frame is
 * scored by that frame. Each frame's scores are kept too. The answer is kept
 * as NudeNet gave it, per frame.
 *
 * A failure is a reason that names no file: NudeNet itself names a frame it
 * cannot read by its position, and its output is never quoted.
 */
final class NudeNetClassifier implements MediaContentClassifier
{
    /** NudeNet's classes kept, and the category each is kept as. */
    private const array CATEGORIES = [
        'FEMALE_BREAST_EXPOSED' => ContentCategory::BreastExposed,
        'FEMALE_GENITALIA_EXPOSED' => ContentCategory::GenitalsExposed,
        'MALE_GENITALIA_EXPOSED' => ContentCategory::GenitalsExposed,
        'ANUS_EXPOSED' => ContentCategory::GenitalsExposed,
        'BUTTOCKS_EXPOSED' => ContentCategory::ButtocksExposed,
    ];

    /** What the launcher exits with when a frame it was given cannot be read. */
    private const int UNREADABLE_FRAME_EXIT = 2;

    public function __construct(private readonly MediaToolRunner $runner) {}

    public function name(): string
    {
        return 'nudenet';
    }

    public function modelVersion(): ?string
    {
        $model = config('media.classification.nudenet.model');

        return is_string($model) && trim($model) !== '' ? trim($model) : null;
    }

    public function classify(ClassificationInput $input): ClassificationResult
    {
        if ($input->frames === []) {
            throw new MediaClassificationFailedException('NudeNet was shown no frame.');
        }

        $timeout = config('media.classification.nudenet.timeout');

        if ($this->modelVersion() === null || ! is_int($timeout) || $timeout < 1) {
            throw new MediaClassificationFailedException('NudeNet is not configured.');
        }

        $started = hrtime(true);

        try {
            $run = $this->runner->run(MediaTool::NudeNet, array_map(fn (ClassificationFrame $frame): string => $frame->path, $input->frames), $timeout);
        } catch (MediaToolUnavailableException) {
            throw new MediaClassificationFailedException('NudeNet could not be started.');
        } catch (MediaToolTimedOutException) {
            throw new MediaClassificationFailedException("NudeNet did not answer within {$timeout} s.");
        } catch (MediaToolInterruptedException) {
            throw new MediaClassificationFailedException('NudeNet was stopped before it answered.');
        }

        if ($run->exitCode === self::UNREADABLE_FRAME_EXIT) {
            throw new MediaClassificationFailedException('NudeNet could not read a frame it was shown.');
        }

        if (! $run->succeeded()) {
            throw new MediaClassificationFailedException("NudeNet failed with exit status {$run->exitCode}.");
        }

        $answers = self::answers($run->output, count($input->frames));
        $frameScores = [];

        foreach ($input->frames as $i => $frame) {
            $frameScores[] = ['at_ms' => $frame->atMs, 'scores' => self::scores($answers[$i])];
        }

        $scores = [];
        $isVideo = ! (count($input->frames) === 1 && $input->frames[0]->label === 'still');

        foreach (array_unique(array_map(fn (ContentCategory $category): string => $category->value, self::CATEGORIES)) as $category) {
            $values = array_map(fn (array $frame): float => $frame['scores'][$category], $frameScores);
            rsort($values);
            $scores[$category] = $isVideo && count($values) > 1 ? $values[1] : $values[0];
        }

        return new ClassificationResult(
            scores: $scores,
            frameScores: $isVideo ? $frameScores : [],
            raw: ['model' => $this->modelVersion(), 'frames' => array_map(
                fn (ClassificationFrame $frame, array $classes): array => ['at_ms' => $frame->atMs, 'classes' => $classes],
                $input->frames,
                $answers,
            )],
            latencyMs: (int) intdiv((int) (hrtime(true) - $started), 1_000_000),
            costMicroUsd: 0,
        );
    }

    /**
     * Each frame's classes and scores, as NudeNet printed them, for exactly
     * the frames it was shown: `frames` a JSON list, in their order, each a
     * JSON object of class names and finite scores. Anything else — an object
     * where the list goes, even one keyed 0, 1, 2…; a class that is not a
     * name; a score that is not a number — is a broken answer, refused whole
     * rather than read as a frame that found nothing. A frame that found
     * nothing may come as `{}` or `[]`.
     *
     * @return list<array<string, float>>
     */
    private static function answers(string $output, int $frames): array
    {
        $broken = new MediaClassificationFailedException('NudeNet answered something other than one score set per frame.');

        try {
            // Objects kept as objects, so a JSON object is never taken for the list of frames.
            $document = json_decode($output, false, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw $broken;
        }

        $answers = $document instanceof stdClass ? ($document->frames ?? null) : null;

        if (! is_array($answers) || ! array_is_list($answers) || count($answers) !== $frames) {
            throw $broken;
        }

        return array_map(function (mixed $classes) use ($broken): array {
            if ($classes === []) {
                return [];
            }

            if (! $classes instanceof stdClass) {
                throw $broken;
            }

            $kept = [];

            foreach (get_object_vars($classes) as $class => $score) {
                if (! is_string($class) || ! (is_int($score) || is_float($score)) || ! is_finite((float) $score)) {
                    throw $broken;
                }

                $kept[$class] = max(0.0, min(1.0, (float) $score));
            }

            return $kept;
        }, $answers);
    }

    /**
     * One frame's classes as the project's categories, each at the highest
     * score of the classes kept as it; 0 where NudeNet found none of them.
     *
     * @param  array<string, float>  $classes
     * @return array<string, float>
     */
    private static function scores(array $classes): array
    {
        $scores = [];

        foreach (self::CATEGORIES as $class => $category) {
            $scores[$category->value] = max($scores[$category->value] ?? 0.0, $classes[$class] ?? 0.0);
        }

        return $scores;
    }
}
