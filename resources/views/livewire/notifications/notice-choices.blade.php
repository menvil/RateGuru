<section data-testid="notice-choices" class="space-y-4" aria-labelledby="notice-choices-heading">
    <div>
        <div class="flex items-baseline justify-between gap-3">
            <h2 id="notice-choices-heading" class="text-base font-semibold text-rg-text">{{ __('ui.notifications.choices.heading') }}</h2>
            <p class="text-sm text-rg-muted" role="status" data-testid="notice-choices-saved">@if ($saved){{ __('ui.actions.saved') }}@endif</p>
        </div>
        <p class="mt-1 text-sm text-rg-muted">{{ __('ui.notifications.choices.lead') }}</p>
    </div>

    <ul class="space-y-3">
        @foreach ($kinds as $kind => $wanted)
            <li class="flex items-start gap-3" wire:key="notice-kind-{{ $kind }}">
                {{-- The kit's checkbox shows no ring on a click; a keyboard's focus still shows. --}}
                <x-ui.checkbox
                    id="notice-kind-{{ $kind }}"
                    data-testid="notice-kind-{{ $kind }}"
                    :checked="$wanted"
                    wire:change="choose('{{ $kind }}', $event.target.checked)"
                    :aria-describedby="in_array($kind, ['votes', 'followers'], true) ? 'notice-kind-'.$kind.'-when' : null"
                    class="mt-0.5 focus-visible:ring-2 focus-visible:ring-rg-accent focus-visible:ring-offset-2 focus-visible:ring-offset-rg-card"
                />
                <div class="min-w-0">
                    {{-- Each key written out whole, so the translation check finds it. --}}
                    <label for="notice-kind-{{ $kind }}" class="block cursor-pointer text-sm font-medium text-rg-text">{{ match ($kind) {
                        'post_comments' => __('ui.notifications.choices.post_comments'),
                        'comment_replies' => __('ui.notifications.choices.comment_replies'),
                        'discussion_replies' => __('ui.notifications.choices.discussion_replies'),
                        'votes' => __('ui.notifications.choices.votes'),
                        'followers' => __('ui.notifications.choices.followers'),
                        'followed_posts' => __('ui.notifications.choices.followed_posts'),
                        'engagement' => __('ui.notifications.choices.engagement'),
                    } }}</label>
                    @if (in_array($kind, ['votes', 'followers'], true))
                        <p id="notice-kind-{{ $kind }}-when" class="mt-0.5 text-xs text-rg-muted">{{ __('ui.notifications.choices.in_the_evening') }}</p>
                    @endif
                </div>
            </li>
        @endforeach
    </ul>
</section>
