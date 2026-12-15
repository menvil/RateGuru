<?php

namespace App\Actions\Translations;

use App\Exceptions\Translations\CannotSuggestSiteTextChangeException;
use App\Filament\Pages\TranslationCenterPage;
use App\Models\SiteTextNote;
use App\Models\User;
use App\Support\Translations\SiteTextCatalog;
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
    public function handle(User $actor, mixed $key, mixed $note): ?SiteTextNote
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

        if ($note === '') {
            SiteTextNote::query()->where('key', $text->key)->delete();

            return null;
        }

        return SiteTextNote::query()->updateOrCreate(['key' => $text->key], ['note' => $note, 'updated_by' => $actor->id]);
    }
}
