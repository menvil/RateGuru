@inject('postImagePresenter', \App\Support\Media\PostImagePresenter::class)
<div
    x-data="{ imageOpen: false, title: '', opening: 0 }"
    {{-- The card's title is shown at once, before the post is loaded, so the room measured for it below the
         header is the room it takes. The picture shows only once the server has answered this opening (each
         numbered by the page): never what an earlier one showed, should the request fail — for another post,
         or for the same post again. --}}
    x-on:open-post-viewer.window="title = $event.detail.title ?? ''; opening++; imageOpen = true; $wire.show($event.detail.postId, opening)"
    data-testid="post-viewer"
>
    <x-ui.modal :title="$post?->title ?? ''" title-dir="auto" title-text="title" state="imageOpen" size="fullscreen" below-header close-on-escape trap-focus autofocus>
        <div x-show="opening !== $wire.answered" class="w-full" data-testid="post-viewer-loading">
            <x-ui.skeleton shape="block" height="h-[60vh]" />
        </div>
        <div x-show="opening === $wire.answered" @if($answered === 0) style="display: none" @endif data-testid="post-viewer-answer">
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
                            :avif-srcset="$image?->avifSrcset"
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
