{{-- Each opening numbered by the page, against the one the server last answered: until they agree — the
     request on its way, or failed, for another post or for the same one again — it shows neither what an
     earlier opening showed nor anything to share. --}}
<div
    x-data="{ shareOpen: false, opening: 0 }"
    x-on:open-share.window="shareOpen = true; opening++; $wire.show($event.detail.postId, opening)"
    data-testid="share-dialog"
>
    <x-ui.modal title="{{ __('sharing.share_this_post') }}" state="shareOpen" size="lg" close-on-escape trap-focus autofocus>
        <div x-show="opening !== $wire.answered" class="space-y-3" data-testid="share-dialog-loading">
            <x-ui.skeleton shape="block" height="h-10" />
            <x-ui.skeleton shape="block" height="h-24" />
        </div>
        <div x-show="opening === $wire.answered" @if($answered === 0) style="display: none" @endif data-testid="share-dialog-answer">
            @if($post)
                {{-- Keyed by the post: the buttons keep their own state (wire:ignore), so another post's are new ones. --}}
                <div wire:key="share-dialog-post-{{ $post->id }}">
                    <x-sharing.share-buttons :post="$post" />
                </div>
            @endif
        </div>
    </x-ui.modal>
</div>
