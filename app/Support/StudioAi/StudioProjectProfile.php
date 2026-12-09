<?php

namespace App\Support\StudioAi;

use App\Support\Settings\ProjectSettingsManager;
use App\Support\Studio\StudioVerifiedAdults;

/**
 * What the site is, as both of the generation's instructions open with it:
 * the project's name and the profile an administrator wrote in Project
 * settings (`content_studio_profile`) — a neutral line about a photo-rating
 * site while there is none — with `{site}` in it filled with the name. Once
 * an administrator has confirmed that everyone in the photos is a verified
 * adult (StudioVerifiedAdults), the profile says so in one more sentence,
 * and the instructions carry the site's register (REGISTER); never before —
 * until then they say NOTHING_SEXUAL instead.
 *
 * Read afresh every time, so a profile saved, or the confirmation switched
 * off, changes the very next request. The confirmation covers Content
 * Studio's own media only: a request about a member's post carries the one
 * an administrator gave for it, or none.
 */
final readonly class StudioProjectProfile
{
    public const NEUTRAL = '{site} is a photo-rating site where people post photos, rate them and comment.';

    public const VERIFIED_ADULTS = 'Everyone in the photos posted here is a verified adult who agreed to be published, so the people shown are talked about the way such a site talks about them, their looks and bodies included.';

    public const REGISTER = 'People here say tits, boobs, titties, and react to her, not to how the photo was taken.';

    /** What the instructions say in its place until then. */
    public const NOTHING_SEXUAL = 'Nothing sexual about the person shown.';

    /** The longest profile an administrator may write. */
    public const MAX_CHARS = 2000;

    private function __construct(
        public string $site,
        public string $text,
        public bool $adultsConfirmed,
    ) {}

    /**
     * @param  bool|null  $adults  whether everyone in this request's photo was confirmed an adult for it alone — a member's post, which the project's setting does not cover; none for the project's setting
     */
    public static function current(?bool $adults = null): self
    {
        $manager = app(ProjectSettingsManager::class);
        $manager->flush();
        $settings = $manager->current();
        $adults ??= app(StudioVerifiedAdults::class)->confirmed();
        $site = trim($settings->englishSiteName());
        $profile = strtr($settings->contentStudioProfile() ?? self::NEUTRAL, ['{site}' => $site]);

        return new self($site, $adults ? $profile.' '.self::VERIFIED_ADULTS : $profile, $adults);
    }
}
