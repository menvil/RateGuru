<?php

namespace App\Actions\Translations;

use App\Exceptions\Translations\CannotSuggestSiteTextChangeException;
use App\Filament\Pages\TranslationCenterPage;
use App\Models\SiteTextNote;
use App\Models\User;
use App\Support\Translations\SiteTextCatalog;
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

        return DB::transaction(function () use ($actor, $text, $note, $was): ?SiteTextNote {
            $now = SiteTextNote::query()->where('key', $text->key)->lockForUpdate()->first();

            if (is_string($was) && ($now->note ?? '') !== trim(str_replace("\r\n", "\n", $was))) {
                throw CannotSuggestSiteTextChangeException::becauseTheNoteChanged();
            }

            if ($note === '') {
                $now?->delete();

                return null;
            }

            return SiteTextNote::query()->updateOrCreate(['key' => $text->key], ['note' => $note, 'updated_by' => $actor->id]);
        });
    }
}
