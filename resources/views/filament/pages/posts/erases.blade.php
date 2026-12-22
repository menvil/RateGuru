{{--
    All that goes with a post erased for good (ErasurePlanQuery): what is
    deleted, the other posts and avatars with the same picture, the games that
    stop, and what else shows it. Expects $erases.
--}}
<x-admin.ui.inline-notice tone="danger">This can’t be undone, by anyone. Only the log of who erased it and why is kept, and a fingerprint that refuses the same file if it is uploaded again.</x-admin.ui.inline-notice>

<div data-testid="erase-takes">
    <div class="rg-admin-section-label">
        <h3 class="rg-admin-section-label__text">What is erased</h3>
    </div>
    <ul class="rg-admin-dialog-facts">
        <li class="rg-admin-dialog-facts__item"><x-admin.ui.icon name="message-square" :size="16" />The post with its comments, votes and reports{{ $erases['files'] > 0 ? ', and its picture or video in every size.' : '. It has no picture.' }}</li>
        @if ($erases['posts'] !== [])
            <li class="rg-admin-dialog-facts__item"><x-admin.ui.icon name="images" :size="16" /><span>{{ count($erases['posts']) }} other {{ \Illuminate\Support\Str::plural('post', count($erases['posts'])) }} with the same picture: {{ implode(', ', array_slice($erases['posts'], 0, 5)) }}{{ count($erases['posts']) > 5 ? ' and '.(count($erases['posts']) - 5).' more' : '' }}</span></li>
        @endif
        @if ($erases['avatars'] !== [])
            <li class="rg-admin-dialog-facts__item"><x-admin.ui.icon name="user" :size="16" /><span>The profile picture of {{ implode(', ', array_slice($erases['avatars'], 0, 5)) }}{{ count($erases['avatars']) > 5 ? ' and '.(count($erases['avatars']) - 5).' more' : '' }}</span></li>
        @endif
        @foreach ($erases['uses'] as $use)
            <li class="rg-admin-dialog-facts__item"><x-admin.ui.icon name="image" :size="16" /><span>{{ $use }}: shown as missing until you replace it</span></li>
        @endforeach
    </ul>
</div>

@include('filament.pages.moderation.games-lost', ['games' => $erases['games'], 'one' => $erases['posts'] === [], 'restorable' => false])

@if ($erases['unknown'] > 0)
    <x-admin.ui.inline-notice tone="warning">{{ number_format($erases['unknown']) }} older {{ $erases['unknown'] === 1 ? 'file has' : 'files have' }} no fingerprint yet, so a copy among them isn’t found. They are read every night.</x-admin.ui.inline-notice>
@endif
