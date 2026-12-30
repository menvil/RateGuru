@php
    /* The steps of a funnel in a list, one after another, each with what it is narrowed to. */
@endphp

<span class="rg-admin-funnels__steps">
    @foreach ($steps as $step)
        @unless ($loop->first)
            <x-admin.ui.icon name="arrow-right" :size="12" class="rg-admin-funnels__to" />
        @endunless
        <span class="rg-admin-funnels__step" title="{{ $step['line'] }}">{{ $step['name'] }}@if ($step['of'] !== null)<span class="rg-admin-funnels__step-of">{{ $step['of'] }}</span>@endif</span>
    @endforeach
</span>
