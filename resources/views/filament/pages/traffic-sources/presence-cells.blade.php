{{--
    A Sites & zones row's Quality columns: its visits, how many opened the
    page, were seen on screen and used, started the game; the share that
    looks like a person's (VisitQuality), and of the signs against it the
    share with any bot flag — which, with how many, on hover — from a
    hosting, cloud or VPN network, in a browser something drives, with a sign
    that counts only together with another; and the share from an address
    the place sent another visit from. What landing pages measure shows “—”
    where none ever measured on these filters ($measured).
--}}
@php
    $share = fn (int $part, int $whole): string => $whole === 0 ? '—' : number_format($part * 100 / $whole, 2).'%';
    $measuredRate = fn (string $what, int $count): array => [$measured ? ($f->presenceRate($what) === null ? '—' : number_format($f->presenceRate($what) * 100, 2).'%') : '—', $measured && $count > 0 ? number_format($count) : null];
    $flagRate = $f->flaggedRate();
    $repeatRate = $f->repeatAddressRate();
    $flagTip = implode(', ', array_map(fn (string $word, int $count): string => $word.' '.number_format($count), array_keys($f->flags()), $f->flags()));
    $cells = [
        'seen' => $measuredRate('seen', $f->seen),
        'engaged' => $measuredRate('engaged', $f->engaged),
    ];
    $signs = [
        'datacenter' => [$f->presenceRate('datacenter') === null ? '—' : number_format($f->presenceRate('datacenter') * 100, 2).'%', $f->datacenters > 0 ? number_format($f->datacenters) : null],
        'automated' => $measuredRate('automated', $f->automated),
        'mismatched' => $measuredRate('mismatched', $f->mismatched),
    ];
    [$human, $humanCount] = $measuredRate('human', $f->humanLike);
@endphp
<span class="rg-admin-traffic__fig" role="gridcell"><strong>{{ number_format($f->visits) }}</strong></span>
<span class="rg-admin-traffic__fig" role="gridcell"><strong>{{ number_format($f->opened) }}</strong><small>{{ $share($f->opened, $f->visits) }}</small></span>
@foreach ($cells as $key => [$rate, $count])
    <span class="rg-admin-traffic__fig" role="gridcell" data-testid="traffic-site-{{ $key }}"><strong>{{ $rate }}</strong>@if ($count !== null)<small>{{ $count }}</small>@endif</span>
@endforeach
<span class="rg-admin-traffic__fig" role="gridcell"><strong>{{ number_format($f->started) }}</strong><small>{{ $share($f->started, $f->opened) }}</small></span>
<span class="rg-admin-traffic__fig" role="gridcell" data-testid="traffic-site-human"><strong>{{ $human }}</strong>@if ($humanCount !== null)<small>{{ $humanCount }}</small>@endif</span>
<span class="rg-admin-traffic__fig" role="gridcell" @if ($flagTip !== '') title="{{ $flagTip }}" @endif data-testid="traffic-site-flagged">
    <strong>{{ $flagRate === null ? '—' : number_format($flagRate * 100, 2).'%' }}</strong>@if ($f->flagged > 0)<small>{{ number_format($f->flagged) }}</small>@endif
    @if ($flagTip !== '')<span class="rg-admin-sr-only">, {{ $flagTip }}</span>@endif
</span>
@foreach ($signs as $key => [$rate, $count])
    <span class="rg-admin-traffic__fig" role="gridcell" data-testid="traffic-site-{{ $key }}"><strong>{{ $rate }}</strong>@if ($count !== null)<small>{{ $count }}</small>@endif</span>
@endforeach
<span class="rg-admin-traffic__fig" role="gridcell" data-testid="traffic-site-repeat">
    <strong>{{ $repeatRate === null ? '—' : number_format($repeatRate * 100, 2).'%' }}</strong>@if ($f->addressed > 0)<small>of {{ number_format($f->addressed) }}</small>@endif
</span>
