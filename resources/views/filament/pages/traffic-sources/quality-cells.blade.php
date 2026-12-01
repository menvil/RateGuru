{{--
    A Sites & zones row's two signs of visits that are not people: the share
    with any bot flag, its flags with their counts in a card on hover, focus
    or a tap (flagged-cell); and the share from an address the same place sent
    another visit from, of those whose address is still on record.
--}}
@php
    $repeatRate = $f->repeatAddressRate();
@endphp
@include('filament.pages.traffic-sources.flagged-cell', ['f' => $f])
<span class="rg-admin-traffic__fig" role="gridcell" data-testid="traffic-site-repeat">
    <strong>{{ $repeatRate === null ? '—' : number_format($repeatRate * 100, 2).'%' }}</strong>@if ($f->addressed > 0)<small>of {{ number_format($f->addressed) }}</small>@endif
</span>
