@php
    /*
     * What the table below shows — the library, or the samples removed from
     * it, searched and filtered as the table is — kind by kind (LAY-02):
     * one panel a kind with samples — chosen beside the title (FRM-08) when
     * there are several — with its samples, the median and 90th-percentile
     * words of one, the share with an emoji, and, axis by axis, the share of
     * its samples carrying each label, the most common first (STS-03, the
     * figure printed beside each bar). Drawn afresh when the kinds it shows
     * change.
     */
    $panels = collect($statistics);
    $choices = $panels->mapWithKeys(fn (array $panel): array => [$panel['kind'] => $panel['name']])->all();
@endphp

<x-admin.ui.card
    title="Statistics"
    :description="$removed ? 'For the removed samples the search and filters below show, kind by kind.' : 'For the samples the search and filters below show, kind by kind.'"
    x-data="{ kind: {{ \Illuminate\Support\Js::from($panels->first()['kind']) }} }"
    wire:key="studio-samples-statistics-{{ implode('-', array_keys($choices)) }}"
    data-testid="studio-samples-statistics"
>
    @if (count($choices) >= 2)
        <x-slot:aside>
            <x-admin.ui.segmented label="Kind" :options="$choices" :value="$panels->first()['kind']" compact x-model="kind" />
        </x-slot:aside>
    @endif

    @foreach ($panels as $panel)
        <div class="rg-admin-samples__panel" @if (count($choices) >= 2) x-show="kind === {{ \Illuminate\Support\Js::from($panel['kind']) }}" @if (! $loop->first) x-cloak @endif @endif>
            <dl class="rg-admin-samples__figures">
                <div class="rg-admin-stat">
                    <dt class="rg-admin-stat__label">{{ $panel['name'] }}</dt>
                    <dd class="rg-admin-stat__value">{{ $panel['total'] }}</dd>
                </div>
                <div class="rg-admin-stat">
                    <dt class="rg-admin-stat__label">Median words</dt>
                    <dd class="rg-admin-stat__value">{{ $panel['median'] ?? '—' }}</dd>
                </div>
                <div class="rg-admin-stat">
                    <dt class="rg-admin-stat__label">90th percentile words</dt>
                    <dd class="rg-admin-stat__value">{{ $panel['p90'] ?? '—' }}</dd>
                </div>
                <div class="rg-admin-stat">
                    <dt class="rg-admin-stat__label">With emoji</dt>
                    <dd class="rg-admin-stat__value">{{ $panel['emoji'] }}%</dd>
                </div>
            </dl>

            <div class="rg-admin-samples__axes">
                @foreach ($panel['axes'] as $axis)
                    <section class="rg-admin-samples__axis-panel" aria-label="{{ $panel['name'] }} by {{ \Illuminate\Support\Str::lower($axis['axis']) }}">
                        <div class="rg-admin-section-label"><h3 class="rg-admin-section-label__text">{{ $axis['axis'] }}</h3><span class="rg-admin-section-label__rule"></span></div>
                        @if ($axis['values'] !== [])
                            <ul class="rg-admin-samples__shares">
                                @foreach ($axis['values'] as $share)
                                    <li class="rg-admin-samples__share">
                                        <span class="rg-admin-samples__share-label">{{ $share['label'] }}</span>
                                        <span class="rg-admin-progress" aria-hidden="true"><span class="rg-admin-progress__bar" style="width: {{ $share['percent'] }}%"></span></span>
                                        <span class="rg-admin-samples__share-figure">{{ $share['percent'] }}%</span>
                                    </li>
                                @endforeach
                            </ul>
                        @else
                            <p class="rg-admin-hint">No sample carries a label of this kind.</p>
                        @endif
                    </section>
                @endforeach
            </div>
        </div>
    @endforeach
</x-admin.ui.card>
