{{--
    A result as it goes out when it is shared, drawn the same on every screen
    that shows one — a game's Full Result, a title won in a Duel, a shared
    result's page: the picture (the profile's own, or the game's cover, or the
    profile's sign in the accent's light), and over it the game, the title
    large, and the lines the slot holds under it — the score, whose result it
    is or the site's address, how many players it beats.

    The title is the screen's heading where nothing else is (as="h1"); a
    screen with a heading of its own, a Duel's verdict, gives it the next
    level. A result shown without its profile still names the screen, for a
    screen reader only.

    $picture is an image an administrator chose: a ResponsiveImage, or a
    plain address where the page has only that.
--}}
{{-- Drawn by the game's own styles (resources/css/game.css), on whatever page shows it: once a page, whoever asks first. --}}
@pushOnce('page-styles', 'game-styles')
    @inlineStyles('resources/css/game.css')
@endPushOnce
@props(['game', 'name' => null, 'icon' => '', 'picture' => null, 'as' => 'h1', 'nameTestid' => null])
<div {{ $attributes->class('rg-game__share-card') }}>
    @if ($picture instanceof \App\Support\Media\ResponsiveImage)
        <x-games.picture class="rg-game__share-card-image" :image="$picture" :sized="false" />
    @elseif (is_string($picture) && $picture !== '')
        <img class="rg-game__share-card-image" src="{{ $picture }}" alt="">
    @else
        <span class="rg-game__share-card-glow" aria-hidden="true"><x-ui.icon :name="$icon !== '' ? $icon : 'award'" class="size-16" /></span>
    @endif
    <span class="rg-game__share-card-shade" aria-hidden="true"></span>
    <div class="rg-game__share-card-text">
        <span class="rg-game__share-card-game" {{ \App\Support\Locale\WrittenText::dir($game) }}>{{ $game }}</span>
        @if ($name !== null)
            <{{ $as }} class="rg-game__share-card-profile" {{ \App\Support\Locale\WrittenText::dir($name) }}@if ($nameTestid !== null) data-testid="{{ $nameTestid }}"@endif>{{ $name }}</{{ $as }}>
        @else
            <{{ $as }} class="sr-only">{{ __('games.play.your_result') }}</{{ $as }}>
        @endif
        {{ $slot }}
    </div>
</div>
