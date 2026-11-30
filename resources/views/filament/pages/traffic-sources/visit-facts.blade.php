{{--
    What a visit's landing page measured, folded under its signs: whether it
    looks like a person's, then the page and the browser as the report said
    them (PresenceFactsView). Opened with a click; kept 90 days, as a visit's
    details are.
--}}
<details class="rg-admin-traffic__facts" data-testid="{{ $testid }}">
    <summary class="rg-admin-traffic__facts-toggle">Facts the page measured</summary>
    <dl class="rg-admin-traffic__facts-list">
        @foreach ($facts as [$label, $value])
            <div class="rg-admin-traffic__facts-line">
                <dt>{{ $label }}</dt>
                <dd>{{ $value }}</dd>
            </div>
        @endforeach
    </dl>
</details>
