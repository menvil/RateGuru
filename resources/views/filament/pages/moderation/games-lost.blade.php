{{--
    What hiding posts takes from players: each live game a version of which
    shows one of them (GamesLosingPostsQuery). A published version is never
    changed, so it stops as a whole. Expects $games and $one, whether one post
    is being hidden or several, and, where the posts can't come back,
    $restorable false.
--}}
@foreach ($games as $game)
    <x-admin.ui.inline-notice tone="warning" data-testid="moderation-game-lost">
        @if ($game->whom() !== null)
            The game “{{ $game->title }}” stops for {{ $game->whom() }}: {{ $one ? 'this post is' : 'some of these posts are' }} in {{ $game->place() }}.
            It goes on once {{ ($restorable ?? true) ? ($one ? 'the post is restored, or ' : 'they are restored, or ') : '' }}a version with another post is published and takes over the traffic.
        @else
            {{ $game->versionNames() }} of the game “{{ $game->title }}” {{ count($game->versions) > 1 ? 'stop' : 'stops' }} being given to players: {{ $one ? 'this post is' : 'some of these posts are' }} in {{ $game->place() }}. They get its other versions.
        @endif
        @if (\App\Filament\Resources\Games\GameResource::canAccess())
            <a class="rg-admin-link" href="{{ \App\Filament\Resources\Games\GameResource::getUrl('content', ['record' => $game->gameId, 'set' => $game->setId()]) }}">Open the game’s content</a>
        @endif
    </x-admin.ui.inline-notice>
@endforeach
