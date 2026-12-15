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

    public bool $open = false;

    public function openNotices(): void
    {
        $user = $this->user();

        if ($user === null) {
            return;
        }

        $this->open = true;
        app(ReadTranslationNoticesAction::class)->handle($user);
    }

    public function closeNotices(): void
    {
        $this->open = false;
    }

    public function render(): View
    {
        $user = $this->user();

        return view('livewire.admin.translation-notices', [
            'shown' => $user !== null,
            'unread' => $user?->unreadNotifications()->where('type', SiteTextReviewNotice::class)->count() ?? 0,
            'notices' => $user === null || ! $this->open ? [] : $user->notifications()
                ->where('type', SiteTextReviewNotice::class)
                ->latest()
                ->orderByDesc('id')
                ->limit(self::SHOWN)
                ->get()
                ->map(fn (DatabaseNotification $notice): array => self::notice($notice))
                ->all(),
        ]);
    }

    /** The viewer, while they translate; nobody else has these notices to read. */
    private function user(): ?User
    {
        $user = auth()->user();

        return $user instanceof User && Gate::forUser($user)->allows('translate-content') ? $user : null;
    }

    /** @return array{id: string, text: string, reason: ?string, when: string, url: string, unread: bool} */
    private static function notice(DatabaseNotification $notice): array
    {
        $data = $notice->data;
        $key = (string) ($data['key'] ?? '');
        $locale = (string) ($data['locale'] ?? '');
        $kind = (string) ($data['kind'] ?? 'translation');
        $english = $locale === TranslationCatalogInspector::REFERENCE_LOCALE;
        $locales = app(LocaleManager::class);
        $language = $english ? 'English' : ($locales->isSupported($locale) ? $locales->label($locale) : $locale);
        $what = match ($kind) {
            'question' => "Your question about {$key}",
            'english' => "Your English suggestion for {$key}",
            default => "Your suggestion for {$key}",
        };

        return [
            'id' => $notice->id,
            'text' => match ($data['event'] ?? null) {
                SiteTextReviewNotice::ACCEPTED => "{$what} ({$language}) was accepted. It comes with a release.",
                SiteTextReviewNotice::REJECTED => "{$what} ({$language}) was not accepted.",
                SiteTextReviewNotice::ANSWERED => "{$what} ({$language}) was answered.",
                SiteTextReviewNotice::LIVE => "{$what} ({$language}) is on the site now.",
                default => "{$what} ({$language}) changed.",
            },
            'reason' => is_string($data['reason'] ?? null) ? $data['reason'] : null,
            'when' => $notice->created_at?->diffForHumans() ?? '',
            'url' => SiteTextsPage::getUrl(['locale' => $english ? (string) array_key_first(TranslationCenterPage::targets()) : $locale, 'key' => $key]),
            'unread' => $notice->read_at === null,
        ];
    }
}
