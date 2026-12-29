{{--
    Landing, as the reference draws it: the game's cover, tilted; how long it
    takes; its title and a few lines; the way in; and whose game it is.
--}}
<section class="rg-game__card" data-testid="game-step-landing">
    @if ($game['cover'])
        {{-- The largest thing on the page as it opens: fetched before the font and the scripts. --}}
        <x-games.picture class="rg-game__cover" :image="$game['cover']" fetchpriority="high" />
    @endif
    <p class="rg-game__eyebrow">{{ __('games.play.pairs_meta', ['count' => \App\Support\Locale\LocalNumber::format($game['roundCount'])]) }}</p>
    <x-games.headline :text="$shown['title']" />
    @if (($texts['body'] ?? '') !== '')
        <p class="rg-game__lead" {{ $shown['body']->dir() }}>{{ $shown['body'] }}</p>
    @endif
    <button type="button" class="rg-game__button rg-game__button--primary rg-game__button--wide" wire:click="continue" wire:loading.attr="disabled" data-testid="game-start">{{ $shown['button_label']->inline() }} <span class="rg-mirror-rtl" aria-hidden="true">→</span></button>
    @if ((bool) ($data['settings']['show_branding'] ?? true))
        <p class="rg-game__note rg-game__note--center">{{ \App\Support\Locale\IsolatedTranslation::line('games.play.by_site', ['site' => $game['site']]) }}</p>
    @endif
</section>
