<?php

namespace App\Support\StudioAi;

use App\Enums\StudioSampleKind;
use App\Models\StudioPlan;
use App\Models\StudioSample;
use App\Queries\Studio\StudioSamplesQuery;
use App\Queries\Studio\StudioSiteMemoryQuery;

/**
 * Makes the brief of a plan's post request (StudioPostBrief): its title
 * slots, each the profile of a random kept title of the library in the
 * post's language — of any language when that one has too few, of the
 * built-in profiles (StudioBuiltInProfiles) while the library has none —
 * its description slots, each a length drawn from DESCRIPTION_LENGTHS, real
 * titles of the library, and what the site already says.
 */
final class StudioPostBriefs
{
    /** The lengths a description is drawn at, in words: most posts have none, so they are short. */
    public const DESCRIPTION_LENGTHS = [3, 5, 8, 12, 18];

    /** How many real titles of the library the request shows. */
    public const REAL_TITLES = 25;

    public function __construct(
        private readonly StudioSamplesQuery $samples,
        private readonly StudioSiteMemoryQuery $memory,
        private readonly StudioRandom $random,
    ) {}

    public function for(StudioPlan $plan, StudioAnalysisImage $image): StudioPostBrief
    {
        $language = $plan->language !== '' ? $plan->language : StudioLanguage::default();
        $titles = [];

        foreach ($this->titleProfiles($language, self::titleOptions()) as $index => $profile) {
            $titles[] = new StudioTitleSlot('t'.($index + 1), $profile, $profile->lengthIn($this->random));
        }

        $descriptions = [];

        foreach (array_slice($this->random->shuffled(self::DESCRIPTION_LENGTHS), 0, self::descriptionOptions()) as $index => $words) {
            $descriptions[] = ['slot' => 'd'.($index + 1), 'words' => $words];
        }

        $real = $this->samples->pick(StudioSampleKind::Title, $language, [], self::REAL_TITLES);

        if ($real === []) {
            $real = $this->samples->pick(StudioSampleKind::Title, null, [], self::REAL_TITLES);
        }

        return new StudioPostBrief(
            image: $image,
            // A member's post is no media of Content Studio's own: the project's confirmation of adults does not cover it.
            profile: StudioProjectProfile::current($plan->targetsMemberPost() ? false : null),
            language: $language,
            titleSlots: $titles,
            descriptionSlots: $descriptions,
            realTitles: array_map(fn (StudioSample $sample): string => $sample->text, $real),
            memory: $this->memory->recall((int) $plan->id),
        );
    }

    /**
     * As many profiles as there are titles to write: of kept titles in the
     * language, then of any language, then built-in ones.
     *
     * @return list<StudioSlotProfile>
     */
    private function titleProfiles(string $language, int $count): array
    {
        $samples = $this->samples->pick(StudioSampleKind::Title, $language, [], $count);

        if (count($samples) < $count) {
            $taken = array_map(fn (StudioSample $sample): int => $sample->id, $samples);

            foreach ($this->samples->pick(StudioSampleKind::Title, null, [], $count * 2) as $sample) {
                if (count($samples) < $count && ! in_array($sample->id, $taken, true)) {
                    $samples[] = $sample;
                    $taken[] = $sample->id;
                }
            }
        }

        $profiles = array_map(fn (StudioSample $sample): StudioSlotProfile => StudioSlotProfile::ofSample($sample), $samples);
        $builtIn = $this->random->shuffled(StudioBuiltInProfiles::of(StudioSampleKind::Title));

        for ($index = 0; count($profiles) < $count; $index++) {
            $profiles[] = $builtIn[$index % count($builtIn)];
        }

        return $profiles;
    }

    private static function titleOptions(): int
    {
        $count = config('content_studio.post_generation.title_options');

        return is_int($count) ? max(1, min(20, $count)) : 10;
    }

    private static function descriptionOptions(): int
    {
        $count = config('content_studio.post_generation.description_options');

        return is_int($count) ? max(0, min(count(self::DESCRIPTION_LENGTHS), $count)) : 3;
    }
}
