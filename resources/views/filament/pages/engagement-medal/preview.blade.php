{{--
    A medal's Preview tab: who would have it were it switched on now, as it
    is saved — each tier for a medal in tiers — an estimate the condition
    editor's preview makes too, every member's days read as UTC days.
--}}
<x-admin.ui.card title="If it were switched on now" description="As it is saved: save a change first to see what it does. An estimate, each member’s days read as UTC days.">
    <div class="rg-admin-engagement-medal__fields">
        @if ($preview['byHand'])
            <p class="rg-admin-hint">A medal given by hand only goes to whom an administrator gives it.</p>
        @elseif ($preview['error'] !== null)
            <p class="rg-admin-condition__error" role="alert">{{ $preview['error'] }}</p>
        @else
            <dl class="rg-admin-condition__histogram">
                @php
                    $most = max([1, ...array_column($preview['rows'], 'members')]);
                @endphp
                @foreach ($preview['rows'] as $row)
                    <div class="rg-admin-condition__bar rg-admin-engagement-medal__preview-row">
                        <dt>{{ $row['label'] }}</dt>
                        <dd><span style="inline-size: {{ round($row['members'] * 100 / $most, 1) }}%"></span>{{ number_format($row['members']) }} {{ $row['members'] === 1 ? 'member' : 'members' }} · {{ $members > 0 ? round($row['members'] * 100 / $members, 1) : 0 }}%</dd>
                    </div>
                @endforeach
            </dl>
            @if ($saved['status'] === 'active')
                <p class="rg-admin-hint">It is on: members who meet it get it as they do. These are who would have it from scratch.</p>
            @else
                <p class="rg-admin-hint">Switching it on gives it to these members in the background, with its XP, without telling each one on their own.</p>
            @endif
        @endif
    </div>
</x-admin.ui.card>
