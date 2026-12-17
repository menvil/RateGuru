@inject('postImagePresenter', \App\Support\Media\PostImagePresenter::class)
<div
    x-data="{ imageOpen: false, title: '' }"
    {{-- The card's title is shown at once, before the post is loaded, so the room measured for it below the
         header is the room it takes. --}}
    x-on:open-post-viewer.window="title = $event.detail.title ?? ''; imageOpen = true; $wire.show($event.detail.postId)"
    data-testid="post-viewer"
>
    <x-ui.modal :title="$post?->title ?? ''" title-dir="auto" title-text="title" state="imageOpen" size="fullscreen" below-header close-on-escape trap-focus autofocus>
        <div wire:loading wire:target="show" class="w-full" data-testid="post-viewer-loading">
            <x-ui.skeleton shape="block" height="h-[60vh]" />
        </div>
        <div wire:loading.remove wire:target="show">
            @if($post)
                @php
                    // A video plays without its poster's file too: it still shows.
                    $video = $postImagePresenter->video($post, \App\Enums\PostImageContext::Fullscreen);
                    $image = $postImagePresenter->responsive($post, \App\Enums\PostImageContext::Fullscreen);
                @endphp
                @if($post->public_image_url || $video)
                    <div wire:key="post-viewer-{{ $post->id }}">
                        <x-media.post-image
                            :post="$post"
                            :src="$image?->src"
                            :srcset="$image?->srcset"
                            :sizes="$image?->sizes"
                            :width="$image?->width"
                            :height="$image?->height"
                            :video="$video"
                            context="fullscreen"
                            image-testid="post-card-fullscreen-image"
                            loading="lazy"
                        />
                    </div>
                @endif
            @endif
        </div>
    </x-ui.modal>
</div>
