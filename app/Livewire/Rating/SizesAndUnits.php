<?php

namespace App\Livewire\Rating;

use App\Models\User;
use App\Support\Geo\Countries;
use App\Support\Rating\ScaleCountryPreference;
use App\Support\Rating\ViewerRatingScales;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Sizes and units: which country's regional rating scales a visitor sees
 * (docs/rating/configurable-voting.md, "Regional scales") — Automatically,
 * the country they are in, or any country. A card on the settings page, and a
 * dialog the page opens from a question's "Change"; saved for this browser
 * and, for a member, on their account (ScaleCountryPreference). The page is
 * drawn again, its questions in the scale chosen.
 */
final class SizesAndUnits extends Component
{
    /** `card` on the settings page, `dialog` on the site's pages. */
    #[Locked]
    public string $layout = 'card';

    /** A code of App\Support\Geo\Countries; empty for Automatically. */
    public string $country = '';

    /**
     * Whether the dialog was opened: on the site's pages it is drawn empty, reading nothing, until a question's
     * Change opens it.
     */
    public bool $opened = false;

    public function mount(string $layout = 'card'): void
    {
        $this->layout = $layout === 'dialog' ? 'dialog' : 'card';
        $this->country = app(ScaleCountryPreference::class)->current(request(), $this->member()) ?? '';
    }

    public function open(): void
    {
        $this->opened = true;
    }

    public function save(ScaleCountryPreference $preference): void
    {
        $this->validate(['country' => ['nullable', 'string', Rule::in(['', ...array_keys(Countries::all())])]]);

        $preference->choose($this->country === '' ? null : $this->country, $this->member());

        $this->redirect(url()->previous());
    }

    public function render(): View
    {
        if ($this->layout === 'dialog' && ! $this->opened) {
            return view('livewire.rating.sizes-and-units', ['countries' => [], 'automatic' => '']);
        }

        $located = app(ViewerRatingScales::class)->located($this->member());
        $countries = [];

        foreach (array_keys(Countries::all()) as $code) {
            $countries[$code] = ViewerRatingScales::countryName($code);
        }

        $collator = class_exists(\Collator::class) ? new \Collator(app()->getLocale()) : null;
        $collator !== null ? uasort($countries, fn (string $a, string $b): int => (int) $collator->compare($a, $b)) : asort($countries);

        return view('livewire.rating.sizes-and-units', [
            'countries' => $countries,
            'automatic' => $located === null
                ? __('ui.settings.sizes_automatic_unknown')
                : __('ui.settings.sizes_automatic', ['country' => ViewerRatingScales::countryName($located)]),
        ]);
    }

    private function member(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }
}
