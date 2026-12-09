<?php

namespace App\Support\StudioAi;

use App\Support\Settings\ProjectSettingsManager;

/**
 * What the site is, as both of the generation's instructions open with it:
 * the project's name and the profile an administrator wrote in Project
 * settings (`content_studio_profile`) — a neutral line about a photo-rating
 * site while there is none — with `{site}` in it filled with the name. When
 * everyone in the photo is a verified adult, the profile says so in one more
 * sentence, and the instructions carry the site's register (REGISTER);
 * otherwise they say NOTHING_SEXUAL instead.
 *
 * Content Studio's own media — what an administrator uploads into a plan —
 * always are: no setting decides it, and nothing switches it off. A request
 * about a member's post carries the administrator's answer for that request
 * instead, and left unchecked it is no.
 *
 * Read afresh every time, so a profile saved changes the very next request.
 */
final readonly class StudioProjectProfile
{
    public const NEUTRAL = '{site} is a photo-rating site where people post photos, rate them and comment.';

    public const VERIFIED_ADULTS = 'Everyone in the photos posted here is a verified adult who agreed to be published, so the people shown are talked about the way such a site talks about them, their looks and bodies included.';

    public const REGISTER = 'People here say tits, boobs, titties, and react to her, not to how the photo was taken.';

    /** What the instructions say in its place for a photo not known to be of verified adults. */
    public const NOTHING_SEXUAL = 'Nothing sexual about the person shown.';

    /** The longest profile an administrator may write. */
    public const MAX_CHARS = 2000;

    private function __construct(
        public string $site,
        public string $text,
        public bool $adultsConfirmed,
    ) {}

    /**
     * @param  bool|null  $adults  whether everyone in this request's photo was confirmed an adult for it alone — a member's post; none for Content Studio's own media, always of verified adults
     */
    public static function current(?bool $adults = null): self
    {
        $manager = app(ProjectSettingsManager::class);
        $manager->flush();
        $settings = $manager->current();
        $adults ??= true;
        $site = trim($settings->englishSiteName());
        $profile = strtr($settings->contentStudioProfile() ?? self::NEUTRAL, ['{site}' => $site]);

        return new self($site, $adults ? $profile.' '.self::VERIFIED_ADULTS : $profile, $adults);
    }
}
