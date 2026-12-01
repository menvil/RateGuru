<?php

namespace App\Support\Media;

use App\Enums\MediaStatus;
use App\Enums\MediaType;
use App\Enums\MediaVariantName;
use App\Enums\MediaVisibility;
use App\Enums\PostImageContext;
use App\Models\MediaAsset;
use App\Models\MediaVariant;
use App\Models\Post;
use App\Services\Media\MediaLocation;
use App\Services\Media\MediaStorage;
use App\Services\Media\MediaUrlResolver;
use App\Services\Media\ModerationMediaUrlResolver;
use Illuminate\Support\Collection;

/**
 * The only thing that knows a post's image comes from imageAsset — callers
 * never touch disk/path/Storage themselves. Reads the asset's own
 * disk/path/visibility and hands the resolver plain data — the resolver
 * itself never touches the imageAsset relation. responsive() never lazy-loads
 * `variants`: when a caller hasn't eager-loaded `imageAsset.variants`, it
 * falls back to the master-image DTO instead of issuing a query.
 */
final class PostImagePresenter
{
    /**
     * Master is only added to the fullscreen srcset when it isn't
     * drastically larger than post_detail_1920 — otherwise a very high-res
     * upload would make a high-DPR fullscreen viewer fetch a needlessly
     * huge file just because it technically exists. 1.5x is a considered,
     * adjustable threshold, not a value given by spec.
     */
    private const float FULLSCREEN_MASTER_INCLUDE_RATIO = 1.5;

    /**
     * (max-width: 639px) is Tailwind's `sm` breakpoint, below which post
     * cards/panels bleed edge-to-edge in this app. At/above it, each
     * context's own measured container width applies: feed and standalone
     * both use `mx-auto max-w-[820px]` (feed-page.blade.php,
     * post-show.blade.php); the drawer's desktop width is
     * `min(70vw, 1008px)` (.rg-desktop-post-detail-overlay in
     * resources/css/app.css) less its own ~48px horizontal padding;
     * fullscreen's modal is `sm:max-w-[min(96vw,1200px)]`
     * (components/ui/modal.blade.php). These are measured, not copied
     * verbatim from any illustrative example.
     *
     * Each is the slot by media condition, the last unconditional. sizes()
     * caps every slot at the widest file the srcset offers: with `w`
     * descriptors a browser draws the image as wide as its slot, so a photo
     * narrower than the slot would be stretched past its own pixels.
     */
    private const array SIZES = [
        'feed' => ['(max-width: 639px)' => '100vw', '' => '820px'],
        'drawer' => ['(max-width: 1023px)' => '100vw', '' => 'min(70vw, 960px)'],
        'standalone' => ['(max-width: 639px)' => '100vw', '' => '820px'],
        'fullscreen' => ['(max-width: 639px)' => '100vw', '' => 'min(96vw, 1200px)'],
    ];

    public function __construct(
        private readonly MediaUrlResolver $resolver,
        private readonly MediaStorage $storage,
    ) {}

    /**
     * The same presenter for a moderation page: a picture withdrawn from the
     * public disk is shown at the address that serves it to moderators alone
     * (ModerationMediaUrlResolver), so a hidden post still shows what it is.
     */
    public function forModeration(): self
    {
        return new self(new ModerationMediaUrlResolver($this->resolver), $this->storage);
    }

    public function url(Post $post): ?string
    {
        $asset = $post->imageAsset;

        if ($asset === null) {
            return null;
        }

        // A video's own file is its MP4; its picture is its poster.
        if (! self::isStill($asset)) {
            return $this->shareUrl($post);
        }

        return $this->resolver->publicUrlOrNull(new MediaLocation($asset->disk, $asset->path), $asset->visibility);
    }

    /**
     * A small image for a place that shows the post at thumbnail size — the
     * admin posts table: the smallest generated variant, otherwise the master.
     * A list of posts must not make the browser fetch every original upload
     * (up to 16 megapixels each) to draw a few dozen pixels.
     *
     * Like openGraph(), a variant is used only when its file is on disk, so a
     * stale variant row falls through to the next one or to the master rather
     * than to a broken image. Like responsive(), it never lazy-loads
     * `variants` and never resolves a variant for an asset that has no public
     * URL: a caller that did not eager-load imageAsset.variants gets the
     * master.
     */
    public function thumbnailUrl(Post $post): ?string
    {
        return $this->assetThumbnailUrl($post->imageAsset);
    }

    /**
     * thumbnailUrl() for a post image no post holds yet — a Content Studio
     * plan's photo — so nothing has to pretend to be a post to show it.
     */
    public function assetThumbnailUrl(?MediaAsset $asset): ?string
    {
        return $this->smallestUrl($asset, [MediaVariantName::PostFeed640, MediaVariantName::PostFeed1280, MediaVariantName::PostDetail1920]);
    }

    /**
     * A post image at the size an editor shows it: a feed-sized variant when
     * one is on disk, otherwise the master — never the 16-megapixel original
     * when something smaller exists. Like thumbnailUrl(), it never lazy-loads
     * `variants`: a caller that did not eager-load them gets the master.
     */
    public function assetPreviewUrl(?MediaAsset $asset): ?string
    {
        return $this->smallestUrl($asset, [MediaVariantName::PostFeed1280, MediaVariantName::PostDetail1920, MediaVariantName::PostFeed640]);
    }

    /**
     * The picture a share hands to another app as a file: post_detail_1920
     * when it is on disk, otherwise the master. The whole picture, unlike the
     * Open Graph crop, at a size an app takes without complaint, unlike a
     * 16-megapixel original. Like thumbnailUrl(), it never lazy-loads
     * `variants`: a caller that did not eager-load them gets the master.
     */
    public function shareUrl(Post $post): ?string
    {
        $asset = $post->imageAsset;

        if ($asset === null) {
            return null;
        }

        $masterUrl = $this->resolver->publicUrlOrNull(new MediaLocation($asset->disk, $asset->path), $asset->visibility);
        $fallback = self::isStill($asset) ? $masterUrl : null;

        if ($masterUrl === null || ! $asset->relationLoaded('variants')) {
            return $fallback;
        }

        $detail = $this->firstExistingOnDisk(
            $asset->variants->keyBy(fn (MediaVariant $variant): string => $variant->name->value),
            [MediaVariantName::PostDetail1920],
        );

        return $detail === null
            ? $fallback
            : $this->resolver->publicUrl(new MediaLocation($detail->disk, $detail->path), $asset->visibility);
    }

    /**
     * The video or animation a post plays in a context, or null for a photo,
     * for media still processing, and for one with no public file. The feed
     * and the post's pages play the 720 rendition when there is one, the
     * fullscreen viewer the master. Never lazy-loads `variants`: without
     * them it plays the master.
     */
    public function video(Post $post, PostImageContext $context): ?PostVideo
    {
        return $this->assetVideo($post->imageAsset, $context);
    }

    /**
     * What video() plays, for an asset on its own: a Content Studio draft's
     * video, before any post holds it.
     */
    public function assetVideo(?MediaAsset $asset, PostImageContext $context): ?PostVideo
    {
        if ($asset === null || self::isStill($asset) || $asset->status !== MediaStatus::Ready) {
            return null;
        }

        $masterUrl = $this->resolver->publicUrlOrNull(new MediaLocation($asset->disk, $asset->path), $asset->visibility);

        if ($masterUrl === null) {
            return null;
        }

        // The 720 rendition; a master of 720 or less on its short side is
        // that size already, and has no 720 rendition; only a larger master
        // without one falls back to 480.
        $chosen = null;
        $masterShortSide = $asset->width !== null && $asset->height !== null ? min($asset->width, $asset->height) : null;

        if ($asset->relationLoaded('variants') && $context !== PostImageContext::Fullscreen) {
            $variants = $asset->variants->keyBy(fn (MediaVariant $variant): string => $variant->name->value);
            $chosen = $this->firstExisting($variants, [MediaVariantName::Video720]);

            if ($chosen === null && ($masterShortSide === null || $masterShortSide > 720)) {
                $chosen = $this->firstExisting($variants, [MediaVariantName::Video480]);
            }
        }

        return new PostVideo(
            src: $chosen === null ? $masterUrl : $this->resolver->publicUrl(new MediaLocation($chosen->disk, $chosen->path), $asset->visibility),
            poster: $this->posterUrl($asset, $context),
            width: $chosen->width ?? $asset->width,
            height: $chosen->height ?? $asset->height,
            hasAudio: (bool) $asset->has_audio,
        );
    }

    public function responsive(Post $post, PostImageContext $context): ?ResponsiveImage
    {
        return $this->responsiveAsset($post->imageAsset, $context);
    }

    /**
     * responsive() for a post image shown somewhere other than its post — a
     * game round's picture — by its asset alone.
     */
    public function responsiveAsset(?MediaAsset $asset, PostImageContext $context): ?ResponsiveImage
    {
        if ($asset === null) {
            return null;
        }

        $masterUrl = $this->resolver->publicUrlOrNull(new MediaLocation($asset->disk, $asset->path), $asset->visibility);

        // A non-public asset (e.g. MediaVisibility::Private) has no
        // resolvable URL at all — bail out before any variant selection, so
        // behavior doesn't depend on whether `variants` happens to be
        // eager-loaded. Without this check, a private asset with variants
        // loaded would fall through to publicUrl() below (the strict,
        // throwing variant), while the exact same asset with variants NOT
        // loaded would silently return null from the branch below instead —
        // two different behaviors for the same underlying asset.
        if ($masterUrl === null) {
            return null;
        }

        // Never lazy-load: a caller that forgot to eager-load
        // imageAsset.variants gets the master-fallback DTO instead of an
        // N+1 query per post.
        // A video's own file is an MP4, never a picture: only its poster
        // variants are offered, and with none there is no picture.
        $fallback = self::isStill($asset) ? $masterUrl : null;

        if (! $asset->relationLoaded('variants')) {
            return $fallback === null ? null : new ResponsiveImage($fallback, null, null, $asset->width, $asset->height);
        }

        $variants = $asset->variants->keyBy(fn (MediaVariant $variant): string => $variant->name->value);

        $chosen = $this->firstExisting($variants, $this->fallbackChain($context));

        if ($chosen === null) {
            return $fallback === null ? null : new ResponsiveImage($fallback, null, null, $asset->width, $asset->height);
        }

        $srcUrl = $this->resolver->publicUrl(new MediaLocation($chosen->disk, $chosen->path), $asset->visibility);

        $srcsetEntries = $this->srcsetEntries($variants, $this->srcsetMembership($context), $asset->visibility);

        if ($context === PostImageContext::Fullscreen) {
            $detail = $variants->get(MediaVariantName::PostDetail1920->value);

            // The width has to be KNOWN, not merely comparable. PHP coerces null
            // to 0 in a comparison, so an asset whose dimensions were never
            // recorded passed this test and contributed "{$masterUrl} w" — a
            // srcset entry with no descriptor, which is malformed. An unknown
            // width cannot be weighed against the detail variant, so the master
            // simply is not offered.
            if ($fallback !== null && $detail !== null && $asset->width !== null && $asset->width <= $detail->width * self::FULLSCREEN_MASTER_INCLUDE_RATIO) {
                $srcsetEntries[$fallback] = $asset->width;
            }
        }

        return new ResponsiveImage(
            src: $srcUrl,
            srcset: $srcsetEntries === [] ? null : implode(', ', array_map(fn (string $url, int $width): string => "{$url} {$width}w", array_keys($srcsetEntries), $srcsetEntries)),
            sizes: $srcsetEntries === [] ? null : self::sizes($context, max($srcsetEntries)),
            width: $chosen->width,
            height: $chosen->height,
        );
    }

    /**
     * The context's slots (SIZES), each no wider than the widest file
     * offered: a photo is never drawn past its own pixels, however small it
     * was uploaded, and one wider than the slot keeps the slot as it is.
     */
    private static function sizes(PostImageContext $context, int $widest): string
    {
        $slots = [];

        foreach (self::SIZES[$context->value] as $media => $slot) {
            $slots[] = ltrim("{$media} min({$slot}, {$widest}px)");
        }

        return implode(', ', $slots);
    }

    /**
     * The single, fixed image used for Open Graph / Twitter card meta tags.
     * Fallback chain is open_graph -> post_detail_1920 -> master (never
     * feed_640, which is far too small for a social-share preview). Mirrors
     * responsive()'s private-safety shape exactly: publicUrlOrNull() is
     * checked before any variant lookup, so a private post never exposes an
     * og:image regardless of whether `variants` happens to be eager-loaded,
     * and `variants` is never lazy-loaded.
     *
     * Unlike responsive(), every candidate here is also checked against
     * physical storage (MediaStorage::exists()) before being used: a social
     * crawler that fetches a stale URL and gets a 404 is a much worse,
     * longer-lived outcome (crawlers cache OG previews) than the extra
     * existence check costs on a post-show render. A row whose file is gone
     * is treated exactly like a row that doesn't exist — the chain moves on
     * to the next candidate, and returns null (→ the static placeholder)
     * once every candidate, including the master, is exhausted.
     */
    public function openGraph(Post $post): ?OpenGraphImage
    {
        return $this->openGraphAsset($post->imageAsset);
    }

    /**
     * openGraph() for a picture an administrator chose for a game — its
     * cover, a result profile's share image — by its asset alone.
     */
    public function openGraphAsset(?MediaAsset $asset): ?OpenGraphImage
    {
        if ($asset === null) {
            return null;
        }

        $masterUrl = $this->resolver->publicUrlOrNull(new MediaLocation($asset->disk, $asset->path), $asset->visibility);

        if ($masterUrl === null) {
            return null;
        }

        $fallback = self::isStill($asset) ? $masterUrl : null;

        if (! $asset->relationLoaded('variants')) {
            return $fallback === null ? null : $this->openGraphFromMaster($asset, $fallback);
        }

        $variants = $asset->variants->keyBy(fn (MediaVariant $variant): string => $variant->name->value);

        $chosen = $this->firstExistingOnDisk($variants, [
            MediaVariantName::OpenGraph,
            MediaVariantName::PostDetail1920,
        ]);

        if ($chosen === null) {
            return $fallback === null ? null : $this->openGraphFromMaster($asset, $fallback);
        }

        $url = $this->resolver->publicUrl(new MediaLocation($chosen->disk, $chosen->path), $asset->visibility);

        return new OpenGraphImage($url, $chosen->mime_type, $chosen->width, $chosen->height);
    }

    private function openGraphFromMaster(MediaAsset $asset, string $masterUrl): ?OpenGraphImage
    {
        if (! $this->storage->exists(new MediaLocation($asset->disk, $asset->path))) {
            return null;
        }

        return new OpenGraphImage($masterUrl, $asset->mime_type, $asset->width, $asset->height);
    }

    /**
     * The first of $names on disk for the asset, otherwise its master; no URL
     * for an asset that has none, and the master for one whose variants were
     * not loaded.
     *
     * @param  list<MediaVariantName>  $names
     */
    private function smallestUrl(?MediaAsset $asset, array $names): ?string
    {
        if ($asset === null) {
            return null;
        }

        $masterUrl = $this->resolver->publicUrlOrNull(new MediaLocation($asset->disk, $asset->path), $asset->visibility);
        $fallback = self::isStill($asset) ? $masterUrl : null;

        if ($masterUrl === null || ! $asset->relationLoaded('variants')) {
            return $fallback;
        }

        $smallest = $this->firstExistingOnDisk($asset->variants->keyBy(fn (MediaVariant $variant): string => $variant->name->value), $names);

        return $smallest === null
            ? $fallback
            : $this->resolver->publicUrl(new MediaLocation($smallest->disk, $smallest->path), $asset->visibility);
    }

    /**
     * The still a video shows before it plays. A poster has no srcset, so it
     * is the large one the place can use — the 1280 feed size on a feed card,
     * not the 640 a picture's srcset would start from.
     */
    private function posterUrl(MediaAsset $asset, PostImageContext $context): ?string
    {
        if (! $asset->relationLoaded('variants')) {
            return null;
        }

        $chosen = $this->firstExisting(
            $asset->variants->keyBy(fn (MediaVariant $variant): string => $variant->name->value),
            match ($context) {
                PostImageContext::Feed, PostImageContext::Drawer => [MediaVariantName::PostFeed1280, MediaVariantName::PostDetail1920, MediaVariantName::PostFeed640],
                PostImageContext::Standalone, PostImageContext::Fullscreen => [MediaVariantName::PostDetail1920, MediaVariantName::PostFeed1280, MediaVariantName::PostFeed640],
            },
        );

        return $chosen === null ? null : $this->resolver->publicUrl(new MediaLocation($chosen->disk, $chosen->path), $asset->visibility);
    }

    /**
     * Whether the asset's own file is a picture. A video's or an animation's
     * is its MP4 master; its pictures are the poster's variants.
     */
    private static function isStill(MediaAsset $asset): bool
    {
        return $asset->media_type === MediaType::Image;
    }

    /**
     * @param  Collection<string, MediaVariant>  $variants
     * @param  list<MediaVariantName>  $names
     */
    private function firstExistingOnDisk(Collection $variants, array $names): ?MediaVariant
    {
        foreach ($names as $name) {
            $variant = $variants->get($name->value);

            if ($variant !== null && $this->storage->exists(new MediaLocation($variant->disk, $variant->path))) {
                return $variant;
            }
        }

        return null;
    }

    /**
     * @param  Collection<string, MediaVariant>  $variants
     * @param  list<MediaVariantName>  $names
     */
    private function firstExisting(Collection $variants, array $names): ?MediaVariant
    {
        foreach ($names as $name) {
            $variant = $variants->get($name->value);

            if ($variant !== null) {
                return $variant;
            }
        }

        return null;
    }

    /**
     * Each variant offered, by its URL, with its width.
     *
     * @param  Collection<string, MediaVariant>  $variants
     * @param  list<MediaVariantName>  $names
     * @return array<string, int>
     */
    private function srcsetEntries(Collection $variants, array $names, MediaVisibility $visibility): array
    {
        $entries = [];

        foreach ($names as $name) {
            $variant = $variants->get($name->value);

            if ($variant === null) {
                continue;
            }

            $url = $this->resolver->publicUrl(new MediaLocation($variant->disk, $variant->path), $visibility);
            $entries[$url] = $variant->width;
        }

        return $entries;
    }

    /**
     * The chain considered for `src` (the non-srcset fallback) — deliberately
     * longer than srcsetMembership() for feed/drawer, so an existing
     * detail-sized variant is preferred over falling all the way back to
     * the master even when the feed-sized variants are missing.
     *
     * @return list<MediaVariantName>
     */
    private function fallbackChain(PostImageContext $context): array
    {
        return match ($context) {
            PostImageContext::Feed, PostImageContext::Drawer => [
                MediaVariantName::PostFeed640,
                MediaVariantName::PostFeed1280,
                MediaVariantName::PostDetail1920,
            ],
            PostImageContext::Standalone => [
                MediaVariantName::PostFeed1280,
                MediaVariantName::PostDetail1920,
            ],
            PostImageContext::Fullscreen => [
                MediaVariantName::PostDetail1920,
            ],
        };
    }

    /**
     * @return list<MediaVariantName>
     */
    private function srcsetMembership(PostImageContext $context): array
    {
        return match ($context) {
            PostImageContext::Feed, PostImageContext::Drawer => [
                MediaVariantName::PostFeed640,
                MediaVariantName::PostFeed1280,
            ],
            PostImageContext::Standalone => [
                MediaVariantName::PostFeed1280,
                MediaVariantName::PostDetail1920,
            ],
            PostImageContext::Fullscreen => [
                MediaVariantName::PostDetail1920,
            ],
        };
    }
}
