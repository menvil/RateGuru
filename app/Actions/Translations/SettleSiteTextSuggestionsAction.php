<?php

namespace App\Actions\Translations;

use App\Enums\SiteTextSuggestionKind;
use App\Enums\SiteTextSuggestionStatus;
use App\Filament\Pages\TranslationCenterPage;
use App\Models\SiteTextSuggestion;
use App\Notifications\SiteTextReviewNotice;
use App\Support\Translations\SiteTextCatalog;
use App\Support\Translations\SiteTextReviewNotifier;
use Illuminate\Support\Facades\DB;

/**
 * Marks the accepted changes to the site's own text that a release brought as
 * on the site: the release's catalogs are read, and a change whose line reads
 * the accepted text is closed as Live. Nothing else is decided here — a line a
 * release made something else again stays accepted, for an administrator to
 * see and take back. Run by translations:settle-reviews, so the site says so
 * by itself soon after a deploy.
 *
 * Each change's status is read again under a lock before it is closed, so
 * one taken back meanwhile is left as it now is.
 */
final class SettleSiteTextSuggestionsAction
{
    public function __construct(
        private readonly SiteTextCatalog $catalog,
        private readonly SiteTextReviewNotifier $notifier,
    ) {}

    /** How many changes it found on the site. */
    public function handle(): int
    {
        $target = (string) array_key_first(TranslationCenterPage::targets());
        $settled = 0;

        SiteTextSuggestion::query()
            ->where('status', SiteTextSuggestionStatus::Accepted)
            ->orderBy('id')
            ->chunkById(200, function ($suggestions) use ($target, &$settled): void {
                // On the site as reviewed: the release reads the accepted text, and — for a translation — the English
                // it was made from, as Revert asks. Read over different English, it stays accepted, to be looked at.
                $isLive = function (SiteTextSuggestion $suggestion) use ($target): bool {
                    $english = $suggestion->kind === SiteTextSuggestionKind::English;
                    $text = $this->catalog->find($suggestion->key, $english ? $target : $suggestion->locale);

                    return $suggestion->releaseState($text) === 'live' && ($english || $suggestion->english === null || $text?->english === $suggestion->english);
                };
                $live = $suggestions->filter($isLive)->modelKeys();

                if ($live === []) {
                    return;
                }

                $settled += DB::transaction(function () use ($live, $isLive): int {
                    // Read again under the lock, and asked again: taken back and accepted otherwise meanwhile, it may not be on the site.
                    $locked = SiteTextSuggestion::query()->whereKey($live)->where('status', SiteTextSuggestionStatus::Accepted)->orderBy('id')->lockForUpdate()->get()->filter($isLive)->values();

                    SiteTextSuggestion::query()->whereKey($locked->modelKeys())->update(['status' => SiteTextSuggestionStatus::Live, 'closed_at' => now()]);
                    // Never to whoever decided it: a revert an administrator accepted is theirs, not news to them.
                    $locked->each(fn (SiteTextSuggestion $suggestion) => $this->notifier->tell($suggestion, SiteTextReviewNotice::LIVE, $suggestion->decided_by));

                    return $locked->count();
                });
            });

        return $settled;
    }
}
