<?php

namespace App\Actions\Translations;

use App\Exceptions\Translations\CannotSuggestSiteTextChangeException;
use App\Filament\Pages\TranslationCenterPage;
use App\Models\SiteTextNote;
use App\Models\User;
use App\Support\Translations\SiteTextCatalog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * An administrator writes the note for translators on a line of the site's
 * own text, shown to everyone who translates it in every language; an empty
 * note takes it away. Only for a line the release has. The note stays in the
 * database: it is never part of lang/, nor of a batch file.
 */
final class SaveSiteTextNoteAction
{
    /** The longest a note may be. */
    public const int LIMIT = 2000;

    public function __construct(private readonly SiteTextCatalog $catalog) {}

    /** @throws CannotSuggestSiteTextChangeException */
    /**
     * $was is the note as the writer saw it — "" for none — so one somebody
     * else changed meanwhile is never overwritten unseen; null skips the check.
     */
    public function handle(User $actor, mixed $key, mixed $note, mixed $was = null): ?SiteTextNote
    {
        if (! Gate::forUser($actor)->allows('manage-project-settings')) {
            throw CannotSuggestSiteTextChangeException::becauseUserIsNotAllowed();
        }

        $text = $this->catalog->find($key, (string) array_key_first(TranslationCenterPage::targets()));

        if ($text === null) {
            throw CannotSuggestSiteTextChangeException::becauseTheTextIsUnknown();
        }

        $note = is_string($note) ? trim(str_replace("\r\n", "\n", $note)) : '';

        if (mb_strlen($note) > self::LIMIT) {
            throw CannotSuggestSiteTextChangeException::becauseTheNoteIsTooLong(self::LIMIT);
        }

        return DB::transaction(fn (): ?SiteTextNote => $this->writeOver($text->key, $note, $actor->id, $was));
    }

    /**
     * The line's note made the text given — taken away when it is empty —
     * only over the note $was says was seen ("" for none; null skips the
     * check). Called inside a transaction: the note is locked while it is
     * compared, and a note somebody else wrote first, where there was none,
     * is refused too rather than overwritten.
     *
     * @throws CannotSuggestSiteTextChangeException
     */
    public function writeOver(string $key, string $note, int $actorId, mixed $was): ?SiteTextNote
    {
        $now = SiteTextNote::query()->where('key', $key)->lockForUpdate()->first();

        if (is_string($was) && ($now->note ?? '') !== trim(str_replace("\r\n", "\n", $was))) {
            throw CannotSuggestSiteTextChangeException::becauseTheNoteChanged();
        }

        if ($note === '') {
            $now?->delete();

            return null;
        }

        if ($now !== null) {
            $now->update(['note' => $note, 'updated_by' => $actorId]);

            return $now;
        }

        try {
            return SiteTextNote::query()->create(['key' => $key, 'note' => $note, 'updated_by' => $actorId]);
        } catch (UniqueConstraintViolationException) {
            // Two writers found no note, and the other wrote one first: this one is refused, not laid over it.
            throw CannotSuggestSiteTextChangeException::becauseTheNoteChanged();
        }
    }
}
