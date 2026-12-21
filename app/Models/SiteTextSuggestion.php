<?php

namespace App\Models;

use App\Enums\SiteTextSuggestionKind;
use App\Enums\SiteTextSuggestionStatus;
use App\Support\Translations\SiteText;
use Database\Factories\SiteTextSuggestionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A change suggested to one line of the site's own text, and what became of
 * it (site_text_suggestions). Written only by the suggestion actions —
 * SuggestSiteTextChangeAction and AskAboutSiteTextAction,
 * AnswerSiteTextQuestionAction, and DecideSiteTextSuggestionAction's
 * withdraw and the administrator's accept, reject and Undo accept;
 * BatchSiteTextSuggestionsAction, which puts an accepted one in a batch and
 * takes it out; SettleSiteTextSuggestionsAction, which marks one on the site;
 * RevertSiteTextSuggestionAction, which accepts the change back; and
 * translations:purge-reviews, which deletes what closed a year ago.
 *
 * @property int $id
 * @property string $locale
 * @property string $key
 * @property SiteTextSuggestionKind $kind
 * @property string $current
 * @property string|null $english
 * @property string $proposed
 * @property string|null $why
 * @property bool $from_ai
 * @property SiteTextSuggestionStatus $status
 * @property int|null $author_id
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $accepted
 * @property int|null $batch_id
 * @property string|null $reason
 * @property string|null $answer
 * @property int|null $superseded_by
 * @property Carbon|null $closed_at
 * @property Carbon $created_at
 * @property-read User|null $author
 * @property-read User|null $decider
 * @property-read SiteTextBatch|null $batch
 */
class SiteTextSuggestion extends Model
{
    /** @use HasFactory<SiteTextSuggestionFactory> */
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'kind' => SiteTextSuggestionKind::class,
            'status' => SiteTextSuggestionStatus::class,
            'from_ai' => 'boolean',
            'decided_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /**
     * Whether a release changed the line since this was suggested: the text
     * it changes, or — for a translation — the English it translated. A line
     * no longer in the release is changed too. The one rule, for the action
     * that decides and the page that warns.
     */
    public function isOutdatedFor(?SiteText $text): bool
    {
        if ($text === null) {
            return true;
        }

        return $this->kind === SiteTextSuggestionKind::English
            ? $text->english !== $this->current
            : (string) $text->translation !== $this->current || ($this->english !== null && $text->english !== $this->english);
    }

    /**
     * Whether the release reads the change as it was reviewed: the accepted
     * text, and — for a translation — over the English it was made from. What
     * settling, Undo accept, Revert and the page all go by.
     */
    public function isOnTheSiteAsReviewed(?SiteText $text): bool
    {
        return $this->releaseState($text) === 'live'
            && ($this->kind === SiteTextSuggestionKind::English || $this->english === null || $text?->english === $this->english);
    }

    /**
     * Where an accepted change stands against the release the site runs:
     * "live" once the line reads it, "waiting" while the line reads what it
     * read when it was suggested, "changed" when a release made it something
     * else again — or took the line away.
     */
    public function releaseState(?SiteText $text): string
    {
        $reads = $text === null ? null : self::forms($this->kind === SiteTextSuggestionKind::English ? $text->english : (string) $text->translation);

        return match (true) {
            $reads !== null && $reads === self::forms((string) $this->accepted) => 'live',
            $reads !== null && $reads === self::forms($this->current) => 'waiting',
            default => 'changed',
        };
    }

    /** A line form by form, each trimmed, as a suggestion is held: applied by hand with a stray space, it still reads the same. */
    private static function forms(string $line): string
    {
        return implode('|', array_map(trim(...), explode('|', $line)));
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** @return BelongsTo<SiteTextBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(SiteTextBatch::class, 'batch_id');
    }
}
