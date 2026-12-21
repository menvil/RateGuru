<?php

namespace App\Livewire\Feed;

use App\Enums\FeedContentMode;
use App\Models\User;
use App\Support\Feed\ContentModePreference;
use Illuminate\View\View;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Which posts the feed shows — all, SFW or NSFW — chosen in the header, the
 * menus or the account's settings. The choice is kept in the browser and, for
 * a member, on their account (ContentModePreference); every switcher on the
 * page follows it, and so does the feed.
 */
class ContentModeSwitcher extends Component
{
    public string $mode = '';

    /**
     * 'header' (a dropdown beside the brand), 'compact' (a smaller one, beside
     * the language in the drawer) or 'menu' (the three side by side, in the
     * account's settings).
     */
    public string $layout = 'header';

    public function mount(): void
    {
        // A page opened by a link with ?mode= shows that mode, and keeps it
        // as the visitor's choice, as the feed does: on any page, so the feed
        // opened next shows it too.
        // The SFW feed's own address asks for its mode as ?mode=sfw does (FeedPage::SFW_ROUTE).
        $asked = request()->routeIs(FeedPage::SFW_ROUTE)
            ? FeedContentMode::Sfw
            : FeedContentMode::tryFromInput(request()->query('mode'));
        $user = auth()->user();

        if ($asked !== null) {
            app(ContentModePreference::class)->rememberInBrowser($asked);
        }

        $this->mode = ($asked ?? app(ContentModePreference::class)->current(request(), $user instanceof User ? $user : null))->value;
    }

    public function setContentMode(mixed $mode): void
    {
        $chosen = FeedContentMode::tryFromInput($mode);

        if ($chosen === null) {
            return;
        }

        $user = auth()->user();
        app(ContentModePreference::class)->choose($chosen, $user instanceof User ? $user : null);

        $this->mode = $chosen->value;
        $this->dispatch('content-mode-changed', mode: $chosen->value);
    }

    /** Another switcher on the page, or the feed's own address, chose. */
    #[On('content-mode-changed')]
    public function followContentMode(mixed $mode = null): void
    {
        $chosen = FeedContentMode::tryFromInput($mode);

        if ($chosen !== null) {
            $this->mode = $chosen->value;
        }
    }

    public function render(): View
    {
        return view('livewire.feed.content-mode-switcher', [
            'modes' => FeedContentMode::cases(),
        ]);
    }
}
