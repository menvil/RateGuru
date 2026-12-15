<?php

namespace App\Actions\Translations;

use App\Exceptions\Translations\CannotSaveTranslationException;
use App\Models\User;
use App\Support\Locale\LocaleManager;
use App\Support\Settings\ProjectSettingsManager;
use App\Support\Text\Placeholders;
use App\Support\Translations\ProjectContentSection;
use App\Support\Translations\ProjectTranslationCatalog;
use App\Support\Translations\ProjectTranslationUnit;
use App\Support\Translations\TranslatableField;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Saves one language's translation of one piece of project content — what
 * Translation Center's Save does — where that content already keeps its
 * translations, beside the English its own editor writes. It is the one
 * writer of a translation: the content's editors edit English only.
 *
 * Only the unit id, the language and the text come from the caller, and none
 * of them is trusted: the unit is found again in ProjectTranslationCatalog,
 * from the database, under a lock on its row, and its section, record, field
 * and limits are the catalog's — whatever the browser showed or sent. What is
 * written is that language's entry and nothing else.
 *
 * Any installed language but English may be translated, enabled or not, so a
 * language can be prepared before it is offered. English is the reference text
 * and is changed in the content's own editor.
 *
 * The text is trimmed; a blank one removes the stored translation, and
 * visitors see the English text again — also when that English text has
 * since been cleared, so a stale translation can always be taken away. A text that breaks the field's limits —
 * its maximum length, a single line, every placeholder of the English text —
 * is refused and nothing is written.
 *
 * A save replaces whatever the language stored. A caller that chose its text
 * from an earlier read — a background AI suggestion, made for a translation
 * that was missing or outdated, from English as it was then — saves with
 * handleGuarded() instead, which checks that read again on the locked row.
 *
 * In the same transaction, the English a saved translation was made from is
 * remembered beside it (RecordProjectTranslationSourceAction) — the unit's
 * English as the locked row holds it — and forgotten with a removed one, so
 * a translation is outdated exactly when that English has changed since.
 */
final class UpdateProjectTranslationAction
{
    public function __construct(
        private readonly ProjectTranslationCatalog $catalog,
        private readonly LocaleManager $locales,
        private readonly ProjectSettingsManager $settings,
        private readonly RecordProjectTranslationSourceAction $sources,
    ) {}

    /**
     * @return ProjectTranslationUnit the unit as stored now
     *
     * @throws CannotSaveTranslationException
     */
    public function handle(User $actor, mixed $unitId, mixed $locale, mixed $text): ProjectTranslationUnit
    {
        return $this->save($actor, $unitId, $locale, $text, null);
    }

    /**
     * The same save, made only while the unit is still what the caller
     * decided on. $guard sees the unit as the locked row holds it — after the
     * lock is taken, before anything is written — and throws to refuse; its
     * exception reaches the caller unchanged and nothing is written. Whatever
     * the caller checked on an earlier read is checked again here, where
     * nothing can change in between. The field's limits are checked after
     * it, as for any save.
     *
     * @param  Closure(ProjectTranslationUnit): void  $guard
     *
     * @param-immediately-invoked-callable $guard
     *
     * @return ProjectTranslationUnit the unit as stored now
     *
     * @throws CannotSaveTranslationException
     */
    public function handleGuarded(User $actor, mixed $unitId, mixed $locale, mixed $text, Closure $guard): ProjectTranslationUnit
    {
        return $this->save($actor, $unitId, $locale, $text, $guard);
    }

    /**
     * @param  (Closure(ProjectTranslationUnit): void)|null  $guard
     */
    private function save(User $actor, mixed $unitId, mixed $locale, mixed $text, ?Closure $guard): ProjectTranslationUnit
    {
        if (! Gate::forUser($actor)->allows('manage-project-settings')) {
            throw CannotSaveTranslationException::becauseUserIsNotAllowed();
        }

        if (! is_string($locale) || ! $this->locales->isSupported($locale)) {
            throw CannotSaveTranslationException::becauseLocaleIsNotInstalled();
        }

        if ($locale === TranslatableField::REFERENCE_LOCALE) {
            throw CannotSaveTranslationException::becauseLocaleIsTheReference();
        }

        if (! is_string($text)) {
            throw CannotSaveTranslationException::becauseItIsNotText();
        }

        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));

        $unit = DB::transaction(function () use ($unitId, $locale, $text, $guard): ?ProjectTranslationUnit {
            $written = $this->catalog->write(
                $unitId,
                $locale,
                $text,
                function (ProjectTranslationUnit $unit) use ($guard, $text): void {
                    if ($guard !== null) {
                        $guard($unit);
                    }

                    $this->check($unit, $text);
                },
            );

            if ($written !== null) {
                $this->sources->handle($written, $locale);
            }

            return $written;
        });

        if ($unit === null) {
            throw CannotSaveTranslationException::becauseUnitIsUnknown();
        }

        if (in_array($unit->section, [ProjectContentSection::ProjectSettings, ProjectContentSection::StaticPages], true)) {
            $this->settings->flush();
        }

        return $unit;
    }

    /**
     * The limits of the unit as the locked row holds it. Removing a
     * translation is always allowed — even once the English text has been
     * cleared, when the stored translation would otherwise outlive it and
     * still be served. New text needs English to translate, and is held to
     * the field's limits, characters counted as code points, as the editors
     * count them.
     */
    private function check(ProjectTranslationUnit $unit, string $text): void
    {
        if ($text === '') {
            return;
        }

        if (! $unit->requiresTranslation()) {
            throw CannotSaveTranslationException::becauseThereIsNothingToTranslate();
        }

        if (! $unit->multiline && str_contains($text, "\n")) {
            throw CannotSaveTranslationException::becauseItSpansLines();
        }

        $over = mb_strlen($text) - $unit->maxLength;

        if ($over > 0) {
            throw CannotSaveTranslationException::becauseItIsTooLong($over);
        }

        // Kept in every form, where it may give one for each number.
        $lost = Placeholders::lost($unit->placeholders(), $text, $unit->pluralForms);

        if ($lost !== []) {
            throw CannotSaveTranslationException::becausePlaceholdersAreMissing($lost);
        }
    }
}
