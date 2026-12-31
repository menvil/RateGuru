<?php

namespace App\Livewire\Admin;

use App\Actions\Translations\ReadTranslationNoticesAction;
use App\Filament\Pages\SiteTextsPage;
use App\Filament\Pages\TranslationCenterPage;
use App\Models\User;
use App\Notifications\SiteTextReviewNotice;
use App\Support\Locale\LocaleManager;
use App\Support\Translations\TranslationCatalogInspector;
use Illuminate\Contracts\View\View;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Translation notices: the bell in the Admin v2 top bar for whoever
 * translates — what became of the changes they suggested to the site's own
 * text and the questions they asked: accepted, not accepted, answered, on the
 * site. The count is of those not read yet; opening the list reads them. Each
 * leads to its line in Site texts. Only this panel's notices (SiteTextReviewNotice),
 * never the site's.
 */
final class TranslationNotices extends Component
{
    /** How many the list shows, newest first. */
    private const int SHOWN = 20;

    #[Locked]
    public bool $open = false;

    /**
     * The notices this opening read, shown as new in the list it opens.
     *
     * @var list<string>
     */
    #[Locked]
    public array $justRead = [];

    public function openNotices(): void
    {
        $user = $this->user();

        if ($user === null) {
            return;
        }

        $this->open = true;
        $this->justRead = app(ReadTranslationNoticesAction::class)->handle($user, self::SHOWN);
    }

    public function closeNotices(): void
    {
        $this->open = false;
        $this->justRead = [];
    }

    public function render(): View
    {
        $user = $this->user();
        // A translator's always; an administrator's only once there is something to tell them, so the
        // top bar of every other screen stays as it was. Counted only when drawn: one query a render.
        $shown = $user !== null && (Gate::forUser($user)->allows('keep-translation-notices') || $user->notifications()->where('type', SiteTextReviewNotice::class)->exists());

        return view('livewire.admin.translation-notices', [
            'shown' => $shown,
            'unread' => $shown ? $user->unreadNotifications()->where('type', SiteTextReviewNotice::class)->count() : 0,
            'notices' => ! $shown || ! $this->open ? [] : $this->shownNotices($user),
        ]);
    }

    /**
     * The list: the ones this opening read first, newest first, then the
     * newest others up to SHOWN — so every notice not read yet is reached, a
     * list's worth at a time.
     *
     * @return list<array<string, mixed>>
     */
    private function shownNotices(User $user): array
    {
        $fresh = $user->notifications()->where('type', SiteTextReviewNotice::class)->whereKey($this->justRead)->latest()->orderByDesc('id')->get();
        $rest = $user->notifications()->where('type', SiteTextReviewNotice::class)->whereKeyNot($this->justRead)->latest()->orderByDesc('id')->limit(max(0, self::SHOWN - $fresh->count()))->get();

        return $fresh->map(fn (DatabaseNotification $notice): array => self::notice($notice, true))
            ->concat($rest->map(fn (DatabaseNotification $notice): array => self::notice($notice, false)))
            ->values()
            ->all();
    }

    /** The viewer, while they translate; nobody else has these notices to read. */
    private function user(): ?User
    {
        $user = auth()->user();

        return $user instanceof User && Gate::forUser($user)->allows('translate-content') ? $user : null;
    }

    /** @return array{id: string, key: string, text: string, reason: ?string, when: string, at: string, url: string, unread: bool} */
    private static function notice(DatabaseNotification $notice, bool $new): array
    {
        $data = $notice->data;
        $key = (string) ($data['key'] ?? '');
        $locale = (string) ($data['locale'] ?? '');
        $kind = (string) ($data['kind'] ?? 'translation');
        $english = $locale === TranslationCatalogInspector::REFERENCE_LOCALE;
        $locales = app(LocaleManager::class);
        // An English change is about every language: it is named as English already.
        $language = $english ? '' : ' ('.($locales->isSupported($locale) ? $locales->label($locale) : $locale).')';
        $what = match ($kind) {
            'question' => "Your question about {$key}",
            'english' => "Your English suggestion for {$key}",
            default => "Your suggestion for {$key}",
        };

        return [
            'id' => (string) $notice->id,
            'key' => $key,
            'text' => match ($data['event'] ?? null) {
                SiteTextReviewNotice::ACCEPTED => "{$what}{$language} was accepted. It comes with a release.",
                SiteTextReviewNotice::REJECTED => "{$what}{$language} was not accepted.",
                SiteTextReviewNotice::ANSWERED => "{$what}{$language} was answered.",
                SiteTextReviewNotice::LIVE => "{$what}{$language} is on the site now.",
                SiteTextReviewNotice::REPLACED => "{$what}{$language} was accepted, then replaced by another change to the line.",
                SiteTextReviewNotice::REVERTED => "{$what}{$language} was taken back: the line will read as before, with a release.",
                default => "{$what}{$language} changed.",
            },
            'reason' => is_string($data['reason'] ?? null) ? $data['reason'] : null,
            'when' => $notice->created_at?->diffForHumans() ?? '',
            'at' => $notice->created_at?->format('j M Y, H:i') ?? '',
            'url' => SiteTextsPage::getUrl(['locale' => $english ? (string) array_key_first(TranslationCenterPage::targets()) : $locale, 'key' => $key]),
            'unread' => $new,
        ];
    }
}
