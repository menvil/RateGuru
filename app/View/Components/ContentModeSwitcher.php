<?php

namespace App\View\Components;

use App\Enums\FeedContentMode;
use App\Livewire\Feed\FeedPage;
use App\Models\User;
use App\Support\Feed\ContentModePreference;
use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

/**
 * Which posts the feed shows — all, SFW or NSFW — chosen in the header, the
 * drawer or the account's settings. The choice is kept in the browser and,
 * for a member, on their account (ContentModePreference, through
 * ContentModeController); every switcher on the page follows it, and so does
 * the feed.
 */
final class ContentModeSwitcher extends Component
{
    public FeedContentMode $mode;

    /** @var list<FeedContentMode> */
    public array $modes;

    /**
     * @param  string  $layout  'header' (a dropdown beside the brand), 'compact' (a smaller one, beside the language in
     *                          the drawer) or 'menu' (the three side by side, in the account's settings)
     */
    public function __construct(ContentModePreference $preference, public string $layout = 'header')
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
            $preference->rememberInBrowser($asked);
        }

        $this->mode = $asked ?? $preference->current(request(), $user instanceof User ? $user : null);
        $this->modes = FeedContentMode::cases();
    }

    public function render(): View
    {
        return view('components.content-mode-switcher');
    }
}
