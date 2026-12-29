<span class="rg-admin-funnel__name">
    <span class="rg-admin-funnel__number" aria-hidden="true">{{ $number }}</span>
    <span class="rg-admin-funnel__label">{{ $name['name'] }}</span>
    @if ($name['of'] !== null)
        <span class="rg-admin-funnel__of" title="{{ $name['of'] }}">{{ $name['of'] }}</span>
    @endif
    @if ($last && $funnel['goal'])
        <span class="rg-admin-funnel__goal"><x-admin.ui.icon name="target" :size="12" />Goal</span>
    @endif
</span>
