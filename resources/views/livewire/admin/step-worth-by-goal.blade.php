@php
    /*
     * Traffic sources → Value: what each step is worth, goal by goal
     * (StepWorthByGoal), for the game, source, device and country group
     * chosen. The step's worth first, then a column a goal: its chance from
     * the step and what that is worth. The table scrolls sideways inside the
     * card.
     */
@endphp

<section class="rg-admin-games__value-card rg-admin-step-worth" data-testid="step-worth">
    <header class="rg-admin-games__value-card-head">
        <h3 class="rg-admin-games__value-card-title">What each step is worth, goal by goal</h3>
        <p class="rg-admin-games__note">A step is worth the chance of each goal with a price times that price, added up. Each goal has a chance of its own from every step: how many of those who got there went on to reach it.</p>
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
        <x-admin.ui.empty-state icon="circle-dollar-sign" title="Nothing is worth anything here yet">No step has led to a goal with a price in this slice or any above it.</x-admin.ui.empty-state>
    @else
        <div class="rg-admin-table__scroll rg-admin-step-worth__scroll">
            <div class="rg-admin-table__grid rg-admin-step-worth__table" style="--rg-admin-goal-columns: {{ count($goals) }}" role="table" aria-label="What each step is worth, goal by goal">
                <div class="rg-admin-table__row rg-admin-table__row--head" role="row">
                    <div class="rg-admin-table__cell" role="columnheader">Step reached</div>
                    <div class="rg-admin-table__cell rg-admin-table__cell--numeric" role="columnheader">Worth</div>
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
                            <span class="rg-admin-campaign-goals__figure">{{ $row['value'] }}</span>
                            @if ($row['byHand'] !== null)<span class="rg-admin-campaign-goals__meta">by hand {{ $row['byHand'] }}</span>@endif
                        </div>
                        @foreach ($row['goals'] as $cell)
                            <div @class(['rg-admin-table__cell rg-admin-table__cell--numeric rg-admin-step-worth__cell', 'rg-admin-campaign-goals__first' => $loop->first]) role="cell">
                                @if ($cell['chance'] === null)
                                    <span>—</span>
                                @else
                                    <span>{{ $cell['chance'] }}</span>
                                    <span class="rg-admin-campaign-goals__meta">{{ $cell['value'] }}</span>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endforeach
            </div>
        </div>
        <p class="rg-admin-games__note" data-testid="step-worth-read">
            Counted {{ $read['at'] }} UTC from {{ $read['visits'] }} visits of this slice; each goal, from those of them that had its whole time, as its column says{{ $percent === 100 ? '' : ', at '.$percent.'% of the prices for its countries' }}.{{ $left === 0 ? '' : ' '.$left.' more '.($left === 1 ? 'step has' : 'steps have').' no worth yet.' }}
        </p>
    @endif
</section>
