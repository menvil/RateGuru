{{--
    The set's Usage, read only: each version that froze it and as what — the
    main game, a rival on its Duel's ladder, a rematch — and whether that
    version still takes traffic; then where the set could play as it stands,
    and what it lacks for each. A set belongs to its game alone.
--}}
@if ($usage === null)
    <x-admin.ui.card>
        <x-admin.ui.empty-state icon="layers" title="This content set no longer exists">Choose another set in the set menu.</x-admin.ui.empty-state>
    </x-admin.ui.card>
@else
<div class="rg-admin-games__round">
    <x-admin.ui.card title="Where it plays" description="Versions freeze the set as it stood when they were published. Where a set plays is chosen in Flow and frozen in Versions.">
        @if ($usage['plays'] === [])
            <p class="rg-admin-games__note">Not in a version yet.</p>
        @else
            <dl class="rg-admin-detail-list" data-testid="game-content-usage-plays">
                @foreach ($usage['plays'] as $play)
                    <div class="rg-admin-detail-row">
                        <dt class="rg-admin-detail-row__label">{{ $play['version'] }} · {{ $play['role'] }}</dt>
                        <dd class="rg-admin-detail-row__value">{{ $play['state'] }}</dd>
                    </div>
                @endforeach
            </dl>
        @endif
    </x-admin.ui.card>

    <x-admin.ui.card title="Where it can play" description="As the set stands now, unsaved edits included.">
        <ul class="rg-admin-games__check-list">
            @foreach ($usage['can'] as $place)
                <li @class(['rg-admin-games__check', 'rg-admin-games__check--ok' => $place['ready']])>
                    <x-admin.ui.icon :name="$place['ready'] ? 'circle-check' : 'circle-x'" :size="16" />
                    <span><strong>{{ $place['place'] }}</strong> · {{ $place['ready'] ? 'Ready' : 'Not yet' }}. {{ $place['why'] }}</span>
                </li>
            @endforeach
        </ul>
        <p class="rg-admin-games__note">A set belongs to this game alone.</p>
    </x-admin.ui.card>
</div>
@endif
