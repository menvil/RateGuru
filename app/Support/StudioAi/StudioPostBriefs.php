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
 * post's language — of any language when that one has too few, the built-in
 * profiles (StudioBuiltInProfiles) filling what the library still lacks —
 * its description slots, each a length drawn from DESCRIPTION_LENGTHS, real
 * titles of the library, and what the site already says.
 *
 * Content Studio's own media are always of verified adults, so their brief
 * takes the library as it is. A member's post is not known to be: no title
 * slot and no real title of its brief is horny, a proposal or about her body
 * (StudioSlotProfile::needsVerifiedAdults()) — a neutral built-in profile
 * stands in for such a slot, and such a title is not shown. The titles the
 * site already has (`recently_used_titles`) are a list not to repeat, never
 * an example, and go as they are.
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

    /** @param  StudioSiteMemory|null  $memory  what the site already says, when the caller read it already; the site's own otherwise */
    public function for(StudioPlan $plan, StudioAnalysisMedia $media, ?StudioSiteMemory $memory = null): StudioPostBrief
    {
        $language = $plan->language !== '' ? $plan->language : StudioLanguage::default();
        // A member's post is no media of Content Studio's own, which alone are always of verified adults.
        $profile = StudioProjectProfile::current(! $plan->targetsMemberPost());
        $titles = [];

        foreach ($this->titleProfiles($language, self::titleOptions(), $profile->adultsConfirmed) as $index => $slotProfile) {
            $titles[] = new StudioTitleSlot('t'.($index + 1), $slotProfile, $slotProfile->lengthIn($this->random));
        }

        $descriptions = [];

        foreach (array_slice($this->random->shuffled(self::DESCRIPTION_LENGTHS), 0, self::descriptionOptions()) as $index => $words) {
            $descriptions[] = ['slot' => 'd'.($index + 1), 'words' => $words];
        }

        $real = $this->samples->pick(StudioSampleKind::Title, $language, [], self::REAL_TITLES);

        if ($real === []) {
            $real = $this->samples->pick(StudioSampleKind::Title, null, [], self::REAL_TITLES);
        }

        if (! $profile->adultsConfirmed) {
            $real = array_values(array_filter($real, fn (StudioSample $sample): bool => ! StudioSlotProfile::ofSample($sample)->needsVerifiedAdults()));
        }

        return new StudioPostBrief(
            media: $media,
            profile: $profile,
            language: $language,
            titleSlots: $titles,
            descriptionSlots: $descriptions,
            realTitles: array_map(fn (StudioSample $sample): string => $sample->text, $real),
            memory: $memory ?? $this->memory->recall((int) $plan->id),
        );
    }

    /**
     * As many profiles as there are titles to write: of kept titles in the
     * language, then of any language, then built-in ones — a neutral
     * built-in one in place of each that needs verified adults when the
     * photo is not known to show them.
     *
     * @return list<StudioSlotProfile>
     */
    private function titleProfiles(string $language, int $count, bool $adults): array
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

        $builtIn = $this->random->shuffled($adults ? StudioBuiltInProfiles::of(StudioSampleKind::Title) : StudioBuiltInProfiles::neutral(StudioSampleKind::Title));
        $index = 0;
        $profiles = [];

        foreach ($samples as $sample) {
            $profile = StudioSlotProfile::ofSample($sample);
            $profiles[] = $adults || ! $profile->needsVerifiedAdults() ? $profile : $builtIn[$index++ % count($builtIn)];
        }

        for (; count($profiles) < $count; $index++) {
            $profiles[] = $builtIn[$index % count($builtIn)];
        }

        return $profiles;
    }

    /** How many titles a request writes (`post_generation.title_options`), from one to twenty. */
    public static function titleOptions(): int
    {
        $count = config('content_studio.post_generation.title_options');

        return is_int($count) ? max(1, min(20, $count)) : 10;
    }

    /** How many descriptions a request writes (`post_generation.description_options`), none to one a length. */
    public static function descriptionOptions(): int
    {
        $count = config('content_studio.post_generation.description_options');

        return is_int($count) ? max(0, min(count(self::DESCRIPTION_LENGTHS), $count)) : 3;
    }
}
