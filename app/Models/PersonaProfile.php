<?php

namespace App\Models;

use App\Enums\PersonaActivity;
use App\Enums\PersonaCasing;
use App\Enums\PersonaEmojiFrequency;
use App\Enums\PersonaTemperament;
use App\Enums\PersonaTypos;
use Database\Factories\PersonaProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What Content Studio keeps about a Persona for itself: the languages it
 * writes in — its own first — and its typing habits: how often it uses
 * emoji and which ones, how it capitalises, how many typos it leaves, how
 * forward it is and how often it turns up.
 *
 * A Persona has no written character: the generation picks Personas by
 * language and types their comments in these habits
 * (StudioDiscussionPersona, StudioTypingHabits).
 *
 * Internal and nothing else: the account's public face — its name, username,
 * bio and avatar — stays in `users` like anyone's, and none of this is ever
 * serialized with it. Every field is hidden, so a profile loaded alongside a
 * User and turned into an array or JSON carries no instructions out.
 *
 * Having one does not make an account a Persona; the role does. It is written
 * only by the Content Studio actions (CreatePersonaAction,
 * UpdatePersonaAction) and removed by account anonymization.
 *
 * @property list<string>|null $languages
 * @property list<string>|null $favourite_emoji
 * @property PersonaEmojiFrequency $emoji_frequency
 * @property PersonaCasing $casing
 * @property PersonaTypos $typos
 * @property PersonaTemperament $temperament
 * @property PersonaActivity $activity
 */
#[Fillable(['languages', 'emoji_frequency', 'favourite_emoji', 'casing', 'typos', 'temperament', 'activity'])]
#[Hidden(['languages', 'emoji_frequency', 'favourite_emoji', 'casing', 'typos', 'temperament', 'activity', 'created_by_user_id'])]
class PersonaProfile extends Model
{
    /** @use HasFactory<PersonaProfileFactory> */
    use HasFactory;

    /** The most languages a Persona writes in. */
    public const MOST_LANGUAGES = 5;

    /** The most favourite emoji a Persona has. */
    public const MOST_FAVOURITE_EMOJI = 6;

    /**
     * A new profile's habits, until an administrator says otherwise.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'emoji_frequency' => 'none',
        'casing' => 'normal',
        'typos' => 'none',
        'temperament' => 'mixed',
        'activity' => 'occasional',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'languages' => 'array',
            'favourite_emoji' => 'array',
            'emoji_frequency' => PersonaEmojiFrequency::class,
            'casing' => PersonaCasing::class,
            'typos' => PersonaTypos::class,
            'temperament' => PersonaTemperament::class,
            'activity' => PersonaActivity::class,
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The administrator who created the Persona; null once that account no
     * longer exists at all.
     *
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * The languages it writes in, its own first, as the codes the site's
     * locales have; none for a profile that has never been saved.
     *
     * @return list<string>
     */
    public function languageCodes(): array
    {
        return array_values(array_filter((array) $this->languages, is_string(...)));
    }

    /**
     * A Persona told apart in a list of them in Content Studio: its
     * languages, its own first, and its temperament — “ru, en · Horny”.
     */
    public static function summaryOf(?self $profile): string
    {
        if ($profile === null) {
            return '';
        }

        return implode(' · ', array_filter([
            implode(', ', $profile->languageCodes()),
            $profile->temperament->label(),
        ]));
    }
}
