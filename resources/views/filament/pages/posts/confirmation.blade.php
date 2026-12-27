@php
    /*
     * The moderation confirmations (OVL-01), at the friction each asks for:
     * Reject is light — the reason is optional; Hide is firm — the reason is
     * required, for one post or for every published one selected; Finalize
     * removal and Erase everywhere are irreversible — the red callout, what
     * they do, a required internal reason and an acknowledgement — and Erase
     * lists all that goes with the post. The reason chips are the
     * reasons visitors report with. Each says where it is recorded.
     */
    use App\Filament\Resources\Posts\Pages\ListPosts;

    $action = $confirmation['action'];
    $posts = $confirmation['posts'];
    $one = count($posts) === 1;
    $moderator = auth()->user()?->name;

    [$tone, $icon, $title, $confirm] = match ($action) {
        'reject' => ['default', 'circle-x', 'Reject this post?', 'Reject post'],
        'hide' => ['warning', 'eye-off', $one ? 'Hide this post?' : 'Hide '.count($posts).' posts?', $one ? 'Hide post' : 'Hide '.count($posts).' posts'],
        'erase' => ['danger', 'trash-2', 'Erase everywhere?', 'Erase for good'],
        default => ['danger', 'triangle-alert', 'Finalize removal?', 'Finalize removal'],
    };
    $required = $action !== 'reject';
    $irreversible = in_array($action, ['finalize', 'erase'], true);
    // The confirm button waits for what the server will ask for anyway, as it is typed.
    $waiting = match ($action) {
        'reject' => 'false',
        'hide' => "(\$wire.reason ?? '').trim().length < 3",
        default => "(\$wire.reason ?? '').trim().length < 3 || ! \$wire.acknowledged",
    };
@endphp

<x-admin.ui.confirm-dialog
    id="rg-admin-posts-confirm"
    :tone="$tone"
    :icon="$icon"
    :title="$title"
    wire:key="confirm-{{ $action }}-{{ implode('-', array_column($posts, 'id')) }}"
    x-on:dismiss="$wire.closeConfirmation()"
>
    @if ($action === 'reject')
        <p>It won’t be published. The reason, if you give one, is kept with the decision.</p>
    @elseif ($action === 'hide')
        <p>{{ $one ? 'The post is' : 'The posts are' }} removed from feeds, search and {{ $one ? 'its page' : 'their pages' }}. Restore stays available until the removal is finalized.</p>
    @elseif ($action === 'erase')
        <p>For a complaint, someone’s private photo, or what the law forbids to keep. The post and its files are deleted now, not in {{ \App\Support\Posts\PostRetention::days() }} days.</p>
    @else
        <p>Finalizing is the last moderation step for this post. It is meant for content that must never come back.</p>
    @endif

    <x-slot:details>
        <div class="rg-admin-dialog-subject">
            <span class="rg-admin-dialog-subject__icon" aria-hidden="true"><x-admin.ui.icon :name="$one ? 'image' : 'images'" :size="16" /></span>
            <span class="rg-admin-dialog-subject__text">
                <span class="rg-admin-dialog-subject__title">{{ $one ? $posts[0]['title'] : implode(', ', array_column($posts, 'title')) }}</span>
                <span class="rg-admin-dialog-subject__meta">{{ $one ? $posts[0]['meta'] : implode(' · ', array_map(fn (array $post): string => '#'.$post['id'], $posts)) }}</span>
            </span>
        </div>

        @include('filament.pages.moderation.games-lost', ['games' => $confirmation['games'], 'one' => $one])

        @if ($action === 'finalize')
            <x-admin.ui.inline-notice tone="danger">This can’t be undone. After finalizing, no moderator or administrator can restore this post.</x-admin.ui.inline-notice>

            <div>
                <div class="rg-admin-section-label">
                    <h3 class="rg-admin-section-label__text">What happens</h3>
                </div>
                <ul class="rg-admin-dialog-facts">
                    <li class="rg-admin-dialog-facts__item"><x-admin.ui.icon name="eye-off" :size="16" />The author and visitors lose access permanently.</li>
                    <li class="rg-admin-dialog-facts__item"><x-admin.ui.icon name="lock" :size="16" />Restore is disabled for everyone, administrators included.</li>
                    <li class="rg-admin-dialog-facts__item"><x-admin.ui.icon name="archive" :size="16" />An internal copy is kept under the moderation retention rules, then deleted.</li>
                </ul>
            </div>
        @endif

        @if ($action === 'erase')
            @include('filament.pages.posts.erases', ['erases' => $confirmation['erases']])
        @endif

        @include('filament.pages.moderation.reason', [
            'label' => $irreversible ? 'Internal reason' : 'Moderation reason',
            'required' => $required,
            'limit' => ListPosts::REASON_LIMIT,
            'presets' => $irreversible ? [] : $reasons,
            'hint' => $irreversible ? 'Visible to administrators only. Not shared with the author.' : 'Stored in the moderation log.',
            'acknowledge' => match ($action) {
                'finalize' => 'I understand this post can no longer be restored.',
                'erase' => 'I understand that nobody can bring any of this back.',
                default => null,
            },
        ])
    </x-slot:details>

    <x-slot:footnote>{{ $moderator !== null ? 'Recorded in the moderation log as '.$moderator.'.' : 'Recorded in the moderation log.' }}</x-slot:footnote>

    <x-slot:actions>
        <x-admin.ui.button x-on:click="dismiss()" :autofocus="! $required">Cancel</x-admin.ui.button>
        <x-admin.ui.button
            :variant="$irreversible ? 'danger' : 'primary'"
            wire:click="confirm"
            wire:loading.attr="disabled"
            x-bind:disabled="{{ $waiting }}"
        >{{ $confirm }}</x-admin.ui.button>
    </x-slot:actions>
</x-admin.ui.confirm-dialog>
