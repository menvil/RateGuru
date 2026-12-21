@php
    /*
     * Prizes (EngagementPrizesPage): the tabs Waiting, Given and Refused with their counts; each prize's member,
     * challenge, country and when it was done; for one waiting, what to weigh and Give or Refuse; for one decided,
     * by whom, when and why. A decision is made in a dialog: a code typed or the next loaded one, or a reason.
     */
    $riskTones = ['low' => 'success', 'medium' => 'warning', 'high' => 'danger'];
    $columns = $tab === 'review'
        ? '--rg-admin-table-columns: minmax(150px, 1fr) minmax(170px, 1.1fr) 90px minmax(220px, 1.4fr) 120px 200px; --rg-admin-table-min-width: 1000px'
        : '--rg-admin-table-columns: minmax(150px, 1fr) minmax(170px, 1.1fr) 90px minmax(220px, 1.4fr) minmax(200px, 1.2fr); --rg-admin-table-min-width: 900px';
@endphp

<div class="rg-admin rg-admin-screen">
    <section class="rg-admin-page-header" aria-labelledby="rg-admin-engagement-prizes-title">
        <div class="rg-admin-page-header__text">
            <h1 id="rg-admin-engagement-prizes-title" class="rg-admin-page-header__title">Prizes</h1>
            <p class="rg-admin-page-header__description">
                The challenge prizes members won, each checked before it is given: give it with a code — the next one loaded on its challenge, or one typed — or refuse it with a reason, and it goes back to the challenge.
            </p>
        </div>
    </section>

    <div class="rg-admin-screen__body">
        <x-admin.ui.tabs label="Prizes by state" :active="$tab" :items="$tabs" />

        <div class="rg-admin-table">
            <div class="rg-admin-table__scroll">
                <div class="rg-admin-table__grid" role="table" aria-label="Prizes" style="{{ $columns }}">
                    <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                        <div class="rg-admin-table__cell" role="columnheader">Member</div>
                        <div class="rg-admin-table__cell" role="columnheader">Challenge</div>
                        <div class="rg-admin-table__cell" role="columnheader">Country</div>
                        <div class="rg-admin-table__cell" role="columnheader">{{ $tab === 'review' ? 'What to weigh' : 'Done' }}</div>
                        @if ($tab === 'review')
                            <div class="rg-admin-table__cell" role="columnheader">Waiting</div>
                            <div class="rg-admin-table__cell rg-admin-table__cell--end" role="columnheader">Decide</div>
                        @else
                            <div class="rg-admin-table__cell" role="columnheader">{{ $tab === 'approved' ? 'Given' : 'Refused' }}</div>
                        @endif
                    </div>
                    @forelse ($rows as $row)
                        <div class="rg-admin-table__row" role="row" wire:key="prize-{{ $row['id'] }}" data-testid="prize-row">
                            <div class="rg-admin-table__cell" role="cell">
                                @if ($row['memberUrl'] !== null)
                                    <a href="{{ $row['memberUrl'] }}" class="rg-admin-table__name rg-admin-table__name--link">{{ $row['member'] }}</a>
                                @else
                                    {{ $row['member'] }}
                                @endif
                            </div>
                            <div class="rg-admin-table__cell rg-admin-quests__wrap" role="cell">
                                <a href="{{ $row['challengeUrl'] }}" class="rg-admin-link">{{ $row['challenge'] }}</a>
                                <span class="rg-admin-hint">{{ $row['prize'] }}</span>
                            </div>
                            <div class="rg-admin-table__cell" role="cell">{{ $row['country'] }}</div>
                            @if ($tab === 'review')
                                <div class="rg-admin-table__cell rg-admin-quests__wrap" role="cell">
                                    <x-admin.ui.badge :tone="$riskTones[$row['risk']['level']]">{{ ucfirst($row['risk']['level']) }}</x-admin.ui.badge>
                                    @foreach ($row['risk']['factors'] as $factor)
                                        <span class="rg-admin-hint">{{ $factor }}</span>
                                    @endforeach
                                </div>
                                <div class="rg-admin-table__cell" role="cell">{{ $row['waiting'] }}</div>
                                <div class="rg-admin-table__cell rg-admin-table__cell--end" role="cell">
                                    <x-admin.ui.button size="sm" wire:click="decide({{ $row['id'] }}, 'refuse')">Refuse</x-admin.ui.button>
                                    <x-admin.ui.button size="sm" variant="primary" wire:click="decide({{ $row['id'] }}, 'give')">Give</x-admin.ui.button>
                                </div>
                            @else
                                <div class="rg-admin-table__cell" role="cell">{{ $row['done'] }}</div>
                                <div class="rg-admin-table__cell rg-admin-quests__wrap" role="cell">
                                    {{ $row['decided'] }}
                                    @if ($row['reason'] !== null)
                                        <span class="rg-admin-hint">{{ $row['reason'] }}</span>
                                    @endif
                                </div>
                            @endif
                        </div>
                    @empty
                        <div class="rg-admin-table__row" role="row">
                            <div class="rg-admin-table__cell" role="cell">{{ $tab === 'review' ? 'No prize waiting for a check.' : 'None yet.' }}</div>
                        </div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>

    @if ($decidingPrize !== null)
        <x-admin.ui.confirm-dialog
            :title="$decision === 'give' ? 'Give '.$decidingPrize['member'].' their prize?' : 'Refuse '.$decidingPrize['member'].'’s prize?'"
            :tone="$decision === 'give' ? 'default' : 'warning'"
            :icon="$decision === 'give' ? 'award' : 'ban'"
            id="rg-admin-prize-decision"
            x-on:dismiss="$wire.closeDecision()"
        >
            {{ $decidingPrize['challenge'] }} · {{ $decidingPrize['prize'] }}
            <x-slot:details>
                @if ($decision === 'give')
                    <p class="rg-admin-hint">
                        {{ $decidingPrize['codesLeft'] > 0 ? 'The next of the '.number_format($decidingPrize['codesLeft']).' codes left on its challenge goes to them, or type one here.' : 'No codes are left on its challenge: type the one to give.' }}
                        They get it on their journey and by email.
                    </p>
                    <x-admin.ui.text-field label="Code or link" id="rg-admin-prize-code" :value="$code" hint="Leave it empty to give the next loaded one." wire:model="code" />
                @else
                    <p class="rg-admin-hint">The member is told their prize was not given; the reason stays here. The prize goes back to the challenge.</p>
                    <x-admin.ui.textarea label="Reason" id="rg-admin-prize-reason" :value="$reason" :rows="3" hint="Why, for the log: 5 to 500 characters." wire:model="reason" />
                @endif
                @error('decision')
                    <x-admin.ui.inline-notice tone="warning">{{ $message }}</x-admin.ui.inline-notice>
                @enderror
            </x-slot:details>
            <x-slot:actions>
                <x-admin.ui.button x-on:click="dismiss()">Cancel</x-admin.ui.button>
                <x-admin.ui.button variant="primary" wire:click="confirmDecision">{{ $decision === 'give' ? 'Give the prize' : 'Refuse the prize' }}</x-admin.ui.button>
            </x-slot:actions>
        </x-admin.ui.confirm-dialog>
    @endif
</div>
