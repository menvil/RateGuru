{{--
    Whether the Post step's media is rated SFW or NSFW, and by whom — or why
    not yet (StudioPlanMediaRating). While a check is still on its way it alone
    is read again every few seconds, on screen only, and not at all once the
    check has answered or could no longer be running.
--}}
<p
    @class(['rg-admin-studio__rating-status', 'rg-admin-studio__rating-status--warning' => in_array($status, ['failed', 'stalled'], true)])
    role="status"
    data-testid="studio-photo-rating"
    data-rating-status="{{ $status ?? 'none' }}"
    @if ($status === 'checking') wire:poll.{{ $poll }}s.visible @endif
>
    @switch($status)
        @case('moderator')
            <x-admin.ui.icon name="user" :size="12" />{{ $rated }} · set by a moderator
            @break
        @case('automatic')
            <x-admin.ui.icon name="circle-check" :size="12" />{{ $rated }} · rated automatically
            @break
        @case('waiting')
            <x-admin.ui.icon name="clock" :size="12" />Checked for SFW once it is processed
            @break
        @case('checking')
            <x-admin.ui.icon name="loader" :size="12" class="rg-admin-studio__spinner" />Checking whether it is SFW…
            @break
        @case('stalled')
            <x-admin.ui.icon name="circle-alert" :size="12" />Not rated yet: the automatic check didn’t run — choose by hand
            @break
        @case('failed')
            <x-admin.ui.icon name="circle-alert" :size="12" />Not rated: the automatic check failed — choose by hand
            @break
        @case('undecided')
            <x-admin.ui.icon name="circle-alert" :size="12" />Not rated: the classifiers on this server only record their answers — choose by hand
            @break
        @case('unconfigured')
            <x-admin.ui.icon name="circle-alert" :size="12" />Not checked: no classifier is configured on this server — choose by hand
            @break
    @endswitch
</p>
