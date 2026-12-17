<div
    x-data="{ shareOpen: false }"
    x-on:open-share.window="shareOpen = true; $wire.show($event.detail.postId)"
    data-testid="share-dialog"
>
    <x-ui.modal title="{{ __('sharing.share_this_post') }}" state="shareOpen" size="lg" close-on-escape trap-focus autofocus>
        <div wire:loading.block wire:target="show" class="space-y-3" data-testid="share-dialog-loading">
            <x-ui.skeleton shape="block" height="h-10" />
            <x-ui.skeleton shape="block" height="h-24" />
        </div>
        <div wire:loading.remove wire:target="show">
            @if($post)
                {{-- Keyed by the post: the buttons keep their own state (wire:ignore), so another post's are new ones. --}}
                <div wire:key="share-dialog-post-{{ $post->id }}">
                    <x-sharing.share-buttons :post="$post" />
                </div>
            @endif
        </div>
    </x-ui.modal>
</div>
