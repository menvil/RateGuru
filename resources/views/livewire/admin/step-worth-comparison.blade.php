@php
    /*
     * Traffic sources → Value: each step's worth by the goals with a price
     * beside the one by accounts (StepWorthComparison), for the game, source,
     * device and country group chosen. Both worths and the difference first,
     * then a column a goal: its chance from the step, what that is worth, and
     * the chance the worth by accounts takes for it. The one by accounts is
     * “today’s” while it is in force. The table scrolls sideways inside the card.
     */
    $other = $inForce ? 'By accounts' : 'Today';
    $others = $inForce ? 'The one by accounts' : 'Today’s';
@endphp

<section class="rg-admin-games__value-card rg-admin-step-worth" data-testid="step-worth">
    <header class="rg-admin-games__value-card-head">
        <h3 class="rg-admin-games__value-card-title">{{ $inForce ? 'Worth by goals, beside the one by accounts' : 'Worth by goals, beside today’s' }} <span class="rg-admin-games__value-tag">{{ $inForce ? 'In force' : 'Not in force' }}</span></h3>
        <p class="rg-admin-games__note">{{ $inForce ? 'By accounts' : 'Today' }} a step is worth the chance of a confirmed account times what an account brings on average. By goals it is worth the chance of each goal with a price times that price, added up — so whatever has a price counts, and each by its own chance.</p>
    </header>

    <div class="rg-admin-step-worth__filters">
        @foreach (['of' => 'Steps of', 'source' => 'Source', 'device' => 'Device', 'group' => 'Countries'] as $filter => $label)
            <x-admin.ui.filter-dropdown :label="$label" id="rg-admin-step-worth-{{ $filter }}" class="rg-admin-traffic__campaign-filter rg-admin-goal-filter" :options="$filters[$filter]" :value="$this->{$filter}" wire:model.live="{{ $filter }}" wire:key="step-worth-{{ $filter }}-{{ md5(json_encode($filters[$filter])) }}" />
        @endforeach
    </div>

    @foreach ($notes as $note)
        <x-admin.ui.inline-notice :tone="$note['tone']">{{ $note['text'] }}</x-admin.ui.inline-notice>
    @endforeach

    @if ($read === null)
        <x-admin.ui.inline-notice tone="info" data-testid="step-worth-not-counted">The chances of the goals weren’t counted yet: they are within a few minutes, once the steps of the visits are up to date, and then every night.</x-admin.ui.inline-notice>
    @elseif ($rows === [])
        <x-admin.ui.empty-state icon="circle-dollar-sign" title="Nothing is worth anything here yet">Neither way finds a step that led to a goal with a price in this slice or any above it.</x-admin.ui.empty-state>
    @else
        <div class="rg-admin-table__scroll rg-admin-step-worth__scroll">
            <div class="rg-admin-table__grid rg-admin-step-worth__table" style="--rg-admin-goal-columns: {{ count($goals) }}" role="table" aria-label="What each step is worth, by goals and {{ $inForce ? 'by accounts' : 'today' }}">
                <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                    <div class="rg-admin-table__cell" role="columnheader">Step reached</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">{{ $other }}</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">By goals</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Difference</div>
                    @foreach ($goals as $goal)
                        <div @class(['rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-step-worth__cell', 'rg-admin-campaign-goals__first' => $loop->first]) role="columnheader">
                            <a class="rg-admin-campaign-goals__clip" href="{{ $goal['href'] }}" title="{{ $goal['name'] }}">{{ $goal['name'] }}</a>
                            <span class="rg-admin-campaign-goals__meta">{{ $goal['price'] }}</span>
                            @if ($goal['visits'] !== null)<span class="rg-admin-campaign-goals__meta">{{ $goal['visits'] }} visits</span>@endif
                        </div>
                    @endforeach
                </div>
                @foreach ($rows as $row)
                    <div class="rg-admin-table__row" role="row" wire:key="step-worth-{{ $row['step'] }}" data-testid="step-worth-{{ $row['step'] }}">
                        <div class="rg-admin-table__cell rg-admin-table__cell--padded" role="cell">{{ $row['name'] }}</div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-step-worth__cell" role="cell">
                            <span>{{ $row['byAccounts'] }}</span>
                            @if ($row['byHand'] !== null && ! $inForce)<span class="rg-admin-campaign-goals__meta">by hand {{ $row['byHand'] }}</span>@endif
                        </div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-step-worth__cell" role="cell">
                            <span class="rg-admin-campaign-goals__figure">{{ $row['byGoals'] }}</span>
                            @if ($row['byHand'] !== null && $inForce)<span class="rg-admin-campaign-goals__meta">by hand {{ $row['byHand'] }}</span>@endif
                        </div>
                        <div class="rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-step-worth__cell" role="cell">
                            <span>{{ $row['difference'] }}</span>
                            @if ($row['percent'] !== null && $row['difference'] !== 'none')<span class="rg-admin-campaign-goals__meta">{{ $row['percent'] }}</span>@endif
                        </div>
                        @foreach ($row['goals'] as $cell)
                            <div @class(['rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-step-worth__cell', 'rg-admin-campaign-goals__first' => $loop->first]) role="cell">
                                @if ($cell['chance'] === null)
                                    <span>—</span>
                                @else
                                    <span>{{ $cell['chance'] }}</span>
                                    <span class="rg-admin-campaign-goals__meta">{{ $cell['value'] }}</span>
                                    <span class="rg-admin-campaign-goals__meta">{{ $inForce ? 'by accounts' : 'today' }} {{ $cell['byAccounts'] ?? '—' }}</span>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endforeach
            </div>
        </div>
        <p class="rg-admin-games__note" data-testid="step-worth-read">
            Counted {{ $read['at'] }} UTC. {{ $others }} is from {{ $read['visits'] }} visits of this slice; each goal, from those of them that had its whole time, as its column says{{ $percent === 100 ? '' : ', at '.$percent.'% of the prices for its countries' }}.{{ $left === 0 ? '' : ' '.$left.' more '.($left === 1 ? 'step has' : 'steps have').' no worth either way yet.' }}
        </p>
        <details class="rg-admin-step-worth__why">
            <summary>Why the two differ</summary>
            <ul class="rg-admin-traffic__how-list">
                <li><x-admin.ui.icon name="user-plus" :size="12" /><strong>Account confirmed.</strong> {{ $others }} counts an account for the visit whose source’s window it was signed up in; the goal, for the last visit within a week before it was confirmed.</li>
                <li><x-admin.ui.icon name="newspaper" :size="12" /><strong>Published a post and Came back.</strong> {{ $others }} takes one rate for every account, whatever its visitor did on the way; the goal counts how often those who got to that very step went on to it.</li>
                <li><x-admin.ui.icon name="calendar" :size="12" /><strong>The visits themselves.</strong> A goal that gives 30 days is counted from visits at least 30 days old, and none is counted from days when part of it wasn’t recorded or isn’t kept any more, such as a guest’s vote after 90 days. So a goal can be from fewer visits than the other, and older ones.</li>
                <li><x-admin.ui.icon name="target" :size="12" /><strong>Any other goal.</strong> {{ $others }} doesn’t count it at all, so the chance of it times its price is all difference.</li>
            </ul>
        </details>
    @endif
</section>
