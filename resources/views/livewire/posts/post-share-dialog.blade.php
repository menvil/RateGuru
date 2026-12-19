{{-- The post the dialog was last opened for (requested), against the one the server answered for: until
     they agree — the request on its way, or failed — it shows neither the post before nor anything to share. --}}
<div
    x-data="{ shareOpen: false, requested: null }"
    x-on:open-share.window="shareOpen = true; requested = $event.detail.postId; $wire.show($event.detail.postId)"
    data-testid="share-dialog"
>
    <x-ui.modal title="{{ __('sharing.share_this_post') }}" state="shareOpen" size="lg" close-on-escape trap-focus autofocus>
        <div x-show="requested !== $wire.requestedId" class="space-y-3" data-testid="share-dialog-loading">
            <x-ui.skeleton shape="block" height="h-10" />
            <x-ui.skeleton shape="block" height="h-24" />
        </div>
        <div x-show="requested === $wire.requestedId" @if($requestedId === null) style="display: none" @endif data-testid="share-dialog-answer">
            @if($post)
                {{-- Keyed by the post: the buttons keep their own state (wire:ignore), so another post's are new ones. --}}
                <div wire:key="share-dialog-post-{{ $post->id }}">
                    <x-sharing.share-buttons :post="$post" />
                </div>
            @endif
        </div>
    </x-ui.modal>
</div>
