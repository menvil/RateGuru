{{--
    What hiding posts takes from players: each live game a version of which
    shows one of them (GamesLosingPostsQuery). A published version is never
    changed, so it stops as a whole. Expects $games and $one, whether one post
    is being hidden or several.
--}}
@foreach ($games as $game)
    <x-admin.ui.inline-notice tone="warning" data-testid="moderation-game-lost">
        @if ($game->stops)
            The game “{{ $game->title }}” stops for players: {{ $game->place() }} {{ count($game->pairs) > 1 ? 'show' : 'shows' }} {{ $one ? 'this post' : 'one of these posts' }}.
            It goes on once the post is restored, or a version with another post is published.
        @else
            {{ implode(' and ', $game->versions) }} of the game “{{ $game->title }}” {{ count($game->versions) > 1 ? 'stop' : 'stops' }} for players: {{ $game->place() }} {{ count($game->pairs) > 1 ? 'show' : 'shows' }} {{ $one ? 'this post' : 'one of these posts' }}. Its other versions go on.
        @endif
        @if (\App\Filament\Resources\Games\GameResource::canAccess())
            <a class="rg-admin-link" href="{{ \App\Filament\Resources\Games\GameResource::getUrl('content', ['record' => $game->gameId]) }}">Open the game’s content</a>
        @endif
    </x-admin.ui.inline-notice>
@endforeach
