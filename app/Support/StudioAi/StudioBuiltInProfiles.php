<?php

namespace App\Support\StudioAi;

use App\Enums\StudioSampleKind;

/**
 * The profiles a slot is built on while the sample library has no sample of
 * the kind: a minimal spread of what real titles, comments and replies do,
 * on the library's own labels and at their usual lengths — profiles only,
 * never an example text, which the model would copy. A fresh installation
 * generates with these until its library has samples of its own.
 */
final class StudioBuiltInProfiles
{
    /** What a slot about the person shown is about: a hook is one of the things a visitor notices about her. */
    public const ABOUT_HER = [
        'face', 'eyes', 'lips', 'smile', 'hair', 'breasts', 'butt', 'legs', 'figure', 'skin_tan', 'tattoo_piercing',
        'clothing_lingerie', 'pose', 'gaze',
    ];

    public const TITLES = [
        ['intent' => ['observation'], 'about' => ['nothing_specific'], 'form' => ['fragment'], 'tone' => ['dry'], 'words' => 3],
        ['intent' => ['compliment'], 'about' => ['figure'], 'form' => ['exclamation'], 'tone' => ['enthusiastic'], 'words' => 4],
        ['intent' => ['observation'], 'about' => ['clothing_lingerie'], 'form' => ['fragment'], 'tone' => ['playful'], 'words' => 5],
        ['intent' => ['question'], 'about' => ['nothing_specific'], 'form' => ['question'], 'tone' => ['playful'], 'words' => 6],
        ['intent' => ['compliment'], 'about' => ['smile'], 'form' => ['sentence'], 'tone' => ['tender'], 'words' => 5],
        ['intent' => ['joke'], 'about' => ['setting'], 'form' => ['sentence'], 'tone' => ['funny'], 'words' => 7],
        ['intent' => ['exaggeration'], 'about' => ['breasts'], 'form' => ['fragment'], 'tone' => ['enthusiastic'], 'words' => 4],
        ['intent' => ['observation'], 'about' => ['pose'], 'form' => ['sentence'], 'tone' => ['dry'], 'words' => 6],
        ['intent' => ['horny'], 'about' => ['figure'], 'form' => ['fragment'], 'tone' => ['crude'], 'words' => 3],
        ['intent' => ['to_poster'], 'about' => ['nothing_specific'], 'form' => ['sentence'], 'tone' => ['playful'], 'words' => 8],
    ];

    public const COMMENTS = [
        ['intent' => ['compliment'], 'about' => ['nothing_specific'], 'form' => ['one_word'], 'tone' => ['enthusiastic'], 'words' => 1],
        ['intent' => ['compliment'], 'about' => ['figure'], 'form' => ['exclamation'], 'tone' => ['enthusiastic'], 'words' => 3],
        ['intent' => ['compliment'], 'about' => ['smile'], 'form' => ['sentence'], 'tone' => ['tender'], 'words' => 5],
        ['intent' => ['compliment'], 'about' => ['eyes'], 'form' => ['fragment'], 'tone' => ['tender'], 'words' => 4],
        ['intent' => ['horny'], 'about' => ['breasts'], 'form' => ['sentence'], 'tone' => ['crude'], 'words' => 6],
        ['intent' => ['horny'], 'about' => ['figure'], 'form' => ['exclamation'], 'tone' => ['crude'], 'words' => 2],
        ['intent' => ['sound'], 'about' => ['nothing_specific'], 'form' => ['sound'], 'tone' => ['enthusiastic'], 'words' => 1],
        ['intent' => ['rating'], 'about' => ['nothing_specific'], 'form' => ['fragment'], 'tone' => ['dry'], 'words' => 2],
        ['intent' => ['joke'], 'about' => ['title'], 'form' => ['sentence'], 'tone' => ['funny'], 'words' => 9],
        ['intent' => ['question'], 'about' => ['setting'], 'form' => ['question'], 'tone' => ['naive'], 'words' => 6],
        ['intent' => ['to_poster'], 'about' => ['nothing_specific'], 'form' => ['sentence'], 'tone' => ['enthusiastic'], 'words' => 4],
        ['intent' => ['confession'], 'about' => ['face'], 'form' => ['sentence'], 'tone' => ['tender'], 'words' => 5],
        ['intent' => ['proposal'], 'about' => ['nothing_specific'], 'form' => ['exclamation'], 'tone' => ['playful'], 'words' => 3],
        ['intent' => ['exaggeration'], 'about' => ['legs'], 'form' => ['sentence'], 'tone' => ['funny'], 'words' => 8],
        ['intent' => ['observation'], 'about' => ['clothing_lingerie'], 'form' => ['sentence'], 'tone' => ['playful'], 'words' => 7],
        ['intent' => ['disagreement'], 'about' => ['nothing_specific'], 'form' => ['fragment'], 'tone' => ['dry'], 'words' => 2],
        ['intent' => ['comparison'], 'about' => ['figure'], 'form' => ['two_sentences'], 'tone' => ['funny'], 'words' => 14],
    ];

    public const REPLIES = [
        ['intent' => ['reply_to_other'], 'about' => ['other_commenter'], 'form' => ['sentence'], 'tone' => ['playful'], 'words' => 5],
        ['intent' => ['reply_to_other', 'joke'], 'about' => ['other_commenter'], 'form' => ['sentence'], 'tone' => ['sarcastic'], 'words' => 7],
        ['intent' => ['reply_to_other'], 'about' => ['other_commenter'], 'form' => ['one_word'], 'tone' => ['dry'], 'words' => 2],
    ];

    /**
     * The built-in profiles of exactly this kind that need no photo of
     * verified adults (StudioSlotProfile::needsVerifiedAdults()): what
     * stands in for a profile that does on a member's post no administrator
     * checked.
     *
     * @return list<StudioSlotProfile>
     */
    public static function neutral(StudioSampleKind $kind): array
    {
        $profiles = match ($kind) {
            StudioSampleKind::Title => self::TITLES,
            StudioSampleKind::Description => [],
            StudioSampleKind::Comment => self::COMMENTS,
            StudioSampleKind::Reply => self::REPLIES,
        };

        return array_values(array_filter(
            array_map(fn (array $profile): StudioSlotProfile => StudioSlotProfile::builtIn($kind, $profile), $profiles),
            fn (StudioSlotProfile $profile): bool => ! $profile->needsVerifiedAdults(),
        ));
    }

    /**
     * The built-in profiles of a kind: a comment's take replies too.
     *
     * @return list<StudioSlotProfile>
     */
    public static function of(StudioSampleKind $kind): array
    {
        return match ($kind) {
            StudioSampleKind::Title => array_map(fn (array $profile): StudioSlotProfile => StudioSlotProfile::builtIn($kind, $profile), self::TITLES),
            StudioSampleKind::Description => [],
            StudioSampleKind::Reply => array_map(fn (array $profile): StudioSlotProfile => StudioSlotProfile::builtIn($kind, $profile), self::REPLIES),
            StudioSampleKind::Comment => [
                ...array_map(fn (array $profile): StudioSlotProfile => StudioSlotProfile::builtIn(StudioSampleKind::Comment, $profile), self::COMMENTS),
                ...array_map(fn (array $profile): StudioSlotProfile => StudioSlotProfile::builtIn(StudioSampleKind::Reply, $profile), self::REPLIES),
            ],
        };
    }
}
