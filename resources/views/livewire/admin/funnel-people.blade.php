@php
    use App\Support\Analytics\Funnels\FunnelPeopleChoice;

    /*
     * The people of a step of a funnel, over the funnel's screen
     * (FunnelPeople): who stopped after it or who got to the end, in a
     * sentence; who they are by source, device, country and landing page, a
     * click on one narrowing the list to it; and the list, a page at a time,
     * narrowed by what is picked or one found by their ID. What isn't
     * counted yet is a skeleton in its place.
     */
    $id = 'rg-admin-funnel-people';
    $close = "\$dispatch('look-at-funnel', { people: '' })";
@endphp

<x-admin.ui.drawer
    :id="$id"
    list
    :title="$step === null ? 'These people can’t be shown' : 'Step '.$step.' · '.$name"
    :subtitle="$step === null ? null : $subtitle"
    x-on:dismiss="{!! $close !!}"
    data-testid="funnel-people"
>
    <x-slot:leading><x-admin.ui.icon name="users" :size="18" /></x-slot:leading>

    @if ($step === null)
        <p class="rg-admin-funnel-people__text" data-testid="funnel-people-gone">The funnel was deleted, or what it counts was changed meanwhile.</p>
    @else
        @php
            $people = $looked->toArray();
            $counting = fn (string $what): bool => in_array($what, $waiting, true);
            $narrowed = $looked->only !== [];
        @endphp

        {{-- The page's address says what is looked at here, without asking the page for anything: a reload, or a way back from a journey, finds it again. --}}
        <span hidden wire:key="funnel-people-address-{{ md5(serialize($people)) }}" x-data x-init="$wire.$parent?.$set('people', @js((object) $people), false)"></span>
        <section class="rg-admin-funnel-people__top">
            @if (! $last)
                <x-admin.ui.tabs
                    label="Who"
                    class="rg-admin-funnel-people__tabs"
                    :active="$looked->end ? 'end' : 'stopped'"
                    :items="[
                        ['id' => 'stopped', 'label' => 'Stopped after this step', 'count' => $report === null ? null : number_format($report->stopped()), 'attributes' => ['wire:click' => 'show(false)']],
                        ['id' => 'end', 'label' => $goal ? 'Reached the goal' : 'Got to the end', 'count' => $report === null ? null : number_format($report->finished()), 'attributes' => ['wire:click' => 'show(true)']],
                    ]"
                    data-testid="funnel-people-tabs"
                />
            @endif

            @if (! $reads)
                <x-admin.ui.inline-notice tone="info">The steps of the visits are being brought up to date, so nobody can be counted for now.</x-admin.ui.inline-notice>
            @elseif ($failed !== [])
                <x-admin.ui.inline-notice tone="warning" data-testid="funnel-people-failed">
                    {{ match (true) {
                        count($failed) > 1 => 'These people couldn’t be counted.',
                        in_array('people', $failed, true) => 'Who they are couldn’t be counted.',
                        default => 'The list couldn’t be read.',
                    } }} Try again in a few minutes, or over fewer days.
                    <x-slot:actions><x-admin.ui.button size="sm" icon="refresh-cw" wire:click="tryAgain">Try again</x-admin.ui.button></x-slot:actions>
                </x-admin.ui.inline-notice>
            @endif
            @if ($waiting !== [])
                {{-- What isn't counted yet is asked for, once; a request that never came back says so. --}}
                <div wire:key="funnel-people-read-{{ $asked }}" x-data="{ lost: false }" x-init="$wire.readNext().catch(() => lost = true)" x-show="lost" x-cloak>
                    <x-admin.ui.inline-notice tone="warning" data-testid="funnel-people-lost">
                        Counting took too long or was cut off.
                        <x-slot:actions><x-admin.ui.button size="sm" icon="refresh-cw" wire:click="tryAgain">Count again</x-admin.ui.button></x-slot:actions>
                    </x-admin.ui.inline-notice>
                </div>
            @endif

            @if ($report !== null)
                <p class="rg-admin-funnel-people__text" data-testid="funnel-people-about">{{ $report->about() }}</p>
            @elseif ($counting('people'))
                <p class="rg-admin-funnel-people__text" aria-busy="true"><span class="rg-admin-sr-only">Counting…</span><x-admin.ui.skeleton width="70%" height="14px" class="rg-admin-funnel__skeleton" /></p>
            @endif
        </section>

        @if ($report !== null && $groups['by'] !== null)
            <section class="rg-admin-funnel-people__who" aria-labelledby="{{ $id }}-who">
                <div class="rg-admin-funnel-people__head">
                    <h3 id="{{ $id }}-who" class="rg-admin-label">Who they are</h3>
                    @if (count($groups['options']) > 1)
                        <div wire:key="funnel-people-by-{{ implode('-', array_keys($groups['options'])) }}" x-data="{ by: @js($groups['by']) }" x-init="$watch('by', (by) => $wire.tellApartBy(by))">
                            <x-admin.ui.segmented label="Tell them apart by" id="{{ $id }}-by" :options="array_intersect_key(FunnelPeopleChoice::BY, $groups['options'])" :value="$groups['by']" x-model="by" data-testid="funnel-people-by" />
                        </div>
                    @endif
                </div>
                <div class="rg-admin-funnel-people__group rg-admin-funnel-people__group--head" aria-hidden="true">
                    <span>{{ FunnelPeopleChoice::BY[$groups['by']] }}</span><span></span><span>People</span><span>Share</span><span>{{ $report->rates() }}</span>
                </div>
                <ul class="rg-admin-funnel-people__groups">
                    @foreach ($groups['rows'] as $group)
                        <li wire:key="funnel-people-group-{{ $groups['by'] }}-{{ $group['value'] }}">
                            <button
                                type="button"
                                id="{{ $id }}-group-{{ $loop->index }}"
                                class="rg-admin-funnel-people__group"
                                aria-pressed="{{ ($looked->only[$groups['by']] ?? null) === $group['value'] ? 'true' : 'false' }}"
                                wire:click="narrow(@js($groups['by']), @js($group['value']))"
                                data-testid="funnel-people-group"
                            >
                                <span>{{ $group['label'] }}</span>
                                <span class="rg-admin-analytics__track" aria-hidden="true"><span class="rg-admin-analytics__fill" style="width: {{ $group['width'] }}%"></span></span>
                                <b>{{ $group['people'] }}<span class="rg-admin-sr-only"> people,</span></b>
                                <span>{{ $group['share'] }}<span class="rg-admin-sr-only"> of them.</span></span>
                                <span @class(['rg-admin-funnel-people__most' => $group['most']])><span class="rg-admin-sr-only">{{ $report->rates() }}:</span> {{ $group['rate'] }}</span>
                            </button>
                        </li>
                    @endforeach
                </ul>
                @if ($groups['others'] !== null)
                    <p class="rg-admin-funnel-people__note" data-testid="funnel-people-others">{{ $groups['others'] }}. Pick any of them over the list.</p>
                @endif
            </section>
        @endif

        <section class="rg-admin-funnel-people__list" aria-labelledby="{{ $id }}-list" x-data x-on:funnel-people-paged.window="$nextTick(() => { $refs.list.focus({ preventScroll: true }); $refs.list.scrollIntoView({ block: 'start' }) })">
            <h3 id="{{ $id }}-list" class="rg-admin-label rg-admin-funnel-people__title" tabindex="-1" x-ref="list">The people</h3>

            <div class="rg-admin-funnel-people__bar">
                <x-admin.ui.search-field
                    :id="$id.'-search'"
                    class="rg-admin-funnel-people__search"
                    placeholder="visitor_… or user_… ID"
                    label="Find one of them by ID"
                    :value="$search['q']"
                    clearable
                    wire:model.live.debounce.400ms="q"
                />
                @foreach ($groups['options'] ?? [] as $by => $values)
                    <select id="{{ $id }}-only-{{ $by }}" class="rg-admin-condition__select" aria-label="{{ FunnelPeopleChoice::BY[$by] }}" wire:model.live="only.{{ $by }}" wire:key="funnel-people-only-{{ $by }}" data-testid="funnel-people-only-{{ $by }}">
                        <option value="">{{ FunnelPeopleChoice::BY[$by] }}: any</option>
                        @foreach ($values as $value => $label)
                            <option value="{{ $value }}" wire:key="funnel-people-only-{{ $by }}-{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                @endforeach
                @if (count($days) > 1)
                    <select id="{{ $id }}-only-day" class="rg-admin-condition__select" aria-label="{{ $dated }}, day" wire:model.live="only.day" wire:key="funnel-people-only-day" data-testid="funnel-people-only-day">
                        <option value="">Day: any</option>
                        @foreach ($days as $day => $label)
                            <option value="{{ $day }}" wire:key="funnel-people-only-day-{{ $day }}">{{ $label }}</option>
                        @endforeach
                    </select>
                @endif
                @if ($narrowed || $search['q'] !== '')
                    <x-admin.ui.button variant="ghost" size="sm" icon="x" wire:click="clear" data-testid="funnel-people-clear">Clear</x-admin.ui.button>
                @endif
            </div>

            @if ($rows !== [])
                <div class="rg-admin-funnel-people__table" role="table" aria-label="The people">
                    <div class="rg-admin-funnel-people__row rg-admin-funnel-people__row--head" role="row">
                        <span role="columnheader">Person</span><span role="columnheader">Came from</span><span role="columnheader">Landed on</span><span role="columnheader">{{ $dated }}, UTC</span><span role="columnheader"><span class="rg-admin-sr-only">Journey</span></span>
                    </div>
                    @foreach ($rows as $row)
                        <div class="rg-admin-funnel-people__row" role="row" wire:key="funnel-person-{{ $row['journey'] ?? 'none' }}-{{ $loop->index }}" data-testid="funnel-person">
                            <span role="cell" class="rg-admin-funnel-people__id">{{ $row['journey'] ?? 'No ID' }}@if ($row['note'] !== null)<small>{{ $row['note'] }}</small>@endif</span>
                            <span role="cell">{{ $row['source'] }}@if ($row['on'] !== '')<small>{{ $row['on'] }}</small>@endif</span>
                            <span role="cell"><span class="rg-admin-funnel-people__said">Landed on: </span>{{ $row['landed'] }}</span>
                            <span role="cell">{{ $row['when'] }}@if ($row['after'] !== null)<small>{{ $row['after'] }}</small>@endif</span>
                            <span role="cell" class="rg-admin-funnel-people__open">
                                @if ($row['journey'] !== null)
                                    <x-admin.ui.button size="sm" :autofocus="$row['journey'] === $at" aria-label="Open journey of {{ $row['journey'] }}" x-on:click="$dispatch('open-funnel-journey', {{ \Illuminate\Support\Js::from(['who' => $row['journey'], 'people' => $people, 'q' => $search['q']]) }})" data-testid="funnel-person-journey">Open journey</x-admin.ui.button>
                                @endif
                            </span>
                        </div>
                    @endforeach
                </div>
            @elseif ($search['id'] && $reads)
                <x-admin.ui.empty-state icon="search" title="Not among these people" data-testid="funnel-people-missing">
                    {{ $search['q'] }} isn’t one of them. Journeys finds anyone the site has seen.
                    <x-slot:action><x-admin.ui.button size="sm" x-on:click="$dispatch('open-funnel-journey', {{ \Illuminate\Support\Js::from(['who' => $search['q'], 'people' => $people, 'q' => $search['q']]) }})" data-testid="funnel-people-look-up">Look up in Journeys</x-admin.ui.button></x-slot:action>
                </x-admin.ui.empty-state>
            @elseif ($search['q'] !== '' && $reads)
                <p class="rg-admin-funnel-people__none" data-testid="funnel-people-typing">{{ $search['typing'] ? 'Keep typing: an ID looks like visitor_3f9a12c8 or user_10482.' : 'People are found by ID here: visitor_3f9a12c8 or user_10482.' }}</p>
            @elseif ($counting('crowd'))
                <div aria-busy="true">
                    <span class="rg-admin-sr-only" role="status">Counting…</span>
                    @foreach (range(1, 5) as $row)
                        <div class="rg-admin-funnel-people__row" wire:key="funnel-person-reading-{{ $row }}" aria-hidden="true">
                            @foreach ([110, 130, 90, 90] as $width)
                                <span><x-admin.ui.skeleton :width="$width.'px'" height="14px" class="rg-admin-funnel__skeleton" /></span>
                            @endforeach
                            <span></span>
                        </div>
                    @endforeach
                </div>
            @elseif (in_array('crowd', $failed, true))
                <p class="rg-admin-funnel-people__none">Nobody can be listed until they are counted.</p>
            @elseif ($reads)
                @if ($narrowed)
                    <x-admin.ui.empty-state icon="users" title="Nobody matches" data-testid="funnel-people-none">
                        Nobody here is of everything picked.
                        <x-slot:action><x-admin.ui.button size="sm" wire:click="clear">Show everyone</x-admin.ui.button></x-slot:action>
                    </x-admin.ui.empty-state>
                @else
                    <x-admin.ui.empty-state icon="users" title="Nobody here" data-testid="funnel-people-none">{{ $looked->end ? 'Nobody got to the end in this period yet.' : 'Nobody stopped after this step in this period.' }}</x-admin.ui.empty-state>
                @endif
            @endif

            @if ($paginator !== null)
                <x-admin.ui.pagination :paginator="$paginator" noun="people" note="latest first" action="goToPage" label="Pages of people" data-testid="funnel-people-pages" />
                @if ($more)
                    <p class="rg-admin-funnel-people__note rg-admin-funnel-people__note--list" data-testid="funnel-people-more">The latest {{ number_format($paginator->total()) }} are listed. Pick a day, a source or a country to see those before them.</p>
                @endif
            @endif
        </section>
    @endif

    <x-slot:footer>
        <span class="rg-admin-funnel-people__log"><x-admin.ui.icon name="lock" :size="13" />Each journey opened is written to the log.{{ $step === null || $readAt === null ? '' : ' Figures read '.$readAt.' UTC.' }}</span>
        <x-admin.ui.button x-on:click="dismiss()">Close</x-admin.ui.button>
    </x-slot:footer>
</x-admin.ui.drawer>
