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
use App\Services\Media\MediaDisks;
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
     * The width each context's picture is drawn at, by media condition — the
     * first that holds wins, the last unconditional: what the browser should
     * pick a file for. The conditions are Tailwind's own breakpoints, `lg`
     * (64rem) and `sm` (40rem), so the slot changes where the layout does,
     * whatever the browser's font size. Measured on the rendered pages,
     * because the box is whatever the layout leaves:
     *
     * - feed (the post card, on the feed and on a profile): from `lg` the
     *   sidebars and gutters take 366px; from `sm` 126px; below it the
     *   card's gutters, padding and 32px vote column 94px. The feed's column
     *   stops at 742px and a profile's at 818px; the slot stops at the
     *   profile's, `calc(53.25rem - 34px)` — its 56rem column less the
     *   card's rem padding and gap and its px border and vote column — at
     *   any font size.
     * - standalone (the post's page): 346px, 90px and 74px off the viewport,
     *   the column stopping at 778px.
     * - drawer (the panel's column beside the feed, from `lg`): 60vw less
     *   254px, stopping at 610px; below `lg` the panel covers the page, 67px
     *   and 43px narrower than the viewport.
     * - overlay (the panel over the page): from `lg` the `min(70vw, 1008px)`
     *   panel less 91px; below it as the drawer.
     * - fullscreen: the modal, `sm:max-w-[min(96vw,1200px)]`.
     *
     * The picture fills a box of its own shape (post-image.blade.php), drawn
     * before it loads: as wide as the room, up to the widest copy the srcset
     * offers and the width the height cap leaves it. A slot narrower than
     * that box would have the browser fetch a copy smaller than it is drawn
     * at, so every slot is at least the box's width, and
     * ResponsiveMediaBrowserTest measures each against the pages as drawn.
     * The offsets are in px: a larger font widens the gutters and narrows the
     * box, which only leaves the slot a little wide.
     *
     * Each slot is a list of widths the picture is drawn at most at: sizes()
     * adds the widest file the srcset offers (a photo is never stretched past
     * its own pixels) and the width the context's height cap leaves a photo
     * of its shape (HEIGHT_CAPS), then takes the least.
     */
    private const array SIZES = [
        'feed' => [
            '(min-width: 64rem)' => ['calc(100vw - 366px)', 'calc(53.25rem - 34px)'],
            '(min-width: 40rem)' => ['calc(100vw - 126px)', 'calc(53.25rem - 34px)'],
            '' => ['calc(100vw - 94px)'],
        ],
        'drawer' => [
            '(min-width: 64rem)' => ['calc(60vw - 254px)', '610px'],
            '(min-width: 40rem)' => ['calc(100vw - 67px)'],
            '' => ['calc(100vw - 43px)'],
        ],
        'overlay' => [
            '(min-width: 64rem)' => ['calc(70vw - 91px)', '917px'],
            '(min-width: 40rem)' => ['calc(100vw - 67px)'],
            '' => ['calc(100vw - 43px)'],
        ],
        'standalone' => [
            '(min-width: 64rem)' => ['calc(100vw - 346px)', '778px'],
            '(min-width: 40rem)' => ['calc(100vw - 90px)', '778px'],
            '' => ['calc(100vw - 74px)'],
        ],
        'fullscreen' => [
            '(min-width: 40rem)' => ['96vw', '1200px'],
            '' => ['100vw'],
        ],
    ];

    /**
     * The height each context caps its picture at, in vh (the max-h classes
     * of post-image.blade.php). A portrait photo reaches it before the
     * column's width, so it is drawn narrower than the column: 75vh × 3/4
     * wide in a 75vh feed. The fullscreen viewer's cap depends on the dialog
     * it measures, so it has none here.
     */
    private const array HEIGHT_CAPS = [
        'feed' => 75,
        'drawer' => 70,
        'overlay' => 70,
        'standalone' => 75,
    ];

    public function __construct(
        private readonly MediaUrlResolver $resolver,
        private readonly MediaStorage $storage,
        private readonly MediaDisks $disks,
    ) {}

    /**
     * The same presenter for a moderation page: a picture withdrawn from the
     * public disk is shown at the address that serves it to moderators alone
     * (ModerationMediaUrlResolver), so a hidden post still shows what it is.
     */
    public function forModeration(): self
    {
        return new self(new ModerationMediaUrlResolver($this->resolver, $this->disks), $this->storage, $this->disks);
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
        return $this->smallestUrl($asset, [MediaVariantName::PostFeed640, MediaVariantName::PostFeed960, MediaVariantName::PostFeed1280, MediaVariantName::PostDetail1920]);
    }

    /**
     * A post image at the size an editor shows it: a feed-sized variant when
     * one is on disk, otherwise the master — never the 16-megapixel original
     * when something smaller exists. Like thumbnailUrl(), it never lazy-loads
     * `variants`: a caller that did not eager-load them gets the master.
     */
    public function assetPreviewUrl(?MediaAsset $asset): ?string
    {
        return $this->smallestUrl($asset, [MediaVariantName::PostFeed1280, MediaVariantName::PostDetail1920, MediaVariantName::PostFeed960, MediaVariantName::PostFeed640]);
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
            MediaVariant::byName($asset->variants),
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
            $variants = MediaVariant::byName($asset->variants);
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

        $variants = MediaVariant::byName($asset->variants);

        $chosen = $this->firstExisting($variants, $this->fallbackChain($context));

        if ($chosen === null) {
            return $fallback === null ? null : new ResponsiveImage($fallback, null, null, $asset->width, $asset->height);
        }

        $srcUrl = $this->resolver->publicUrl(new MediaLocation($chosen->disk, $chosen->path), $asset->visibility);

        $offered = $this->offered($variants, $this->srcsetMembership($context));
        $srcsetEntries = $this->srcsetEntries($offered, $asset->visibility);

        if ($context === PostImageContext::Fullscreen) {
            $detail = $variants->get(MediaVariantName::PostDetail1920->value);

            // The width has to be KNOWN, not merely comparable. PHP coerces null
            // to 0 in a comparison, so an asset whose dimensions were never
            // recorded passed this test and contributed "{$masterUrl} w" — a
            // srcset entry with no descriptor, which is malformed. An unknown
            // width cannot be weighed against the detail variant, so the master
            // simply is not offered — nor is one as wide as a file already
            // offered.
            if ($fallback !== null && $detail !== null && $asset->width !== null && $asset->width <= $detail->width * self::FULLSCREEN_MASTER_INCLUDE_RATIO
                && ! in_array($asset->width, $srcsetEntries, true)) {
                $srcsetEntries[$fallback] = $asset->width;
            }
        }

        return new ResponsiveImage(
            src: $srcUrl,
            srcset: $srcsetEntries === [] ? null : self::srcset($srcsetEntries),
            sizes: $srcsetEntries === [] ? null : self::sizes($context, max($srcsetEntries), ...self::shape($asset, $chosen)),
            width: $chosen->width,
            height: $chosen->height,
            // The viewer keeps its WebP: its srcset may end in the master,
            // which has no AVIF copy to offer in its place.
            avifSrcset: $context === PostImageContext::Fullscreen ? null : $this->avifSrcset($variants, $offered, $asset->visibility),
        );
    }

    /**
     * The AVIF copy of each file offered, as a srcset; null unless every one
     * has its copy — an asset made before the copies, or one whose copy came
     * out no smaller than its WebP and was not kept (MediaVariantWriter) —
     * since a browser that takes the AVIF source picks from it alone.
     *
     * @param  Collection<string, MediaVariant>  $variants
     * @param  list<MediaVariant>  $offered
     */
    private function avifSrcset(Collection $variants, array $offered, MediaVisibility $visibility): ?string
    {
        $copies = [];

        foreach ($offered as $variant) {
            $name = $variant->name?->avif();
            $copy = $name === null ? null : $variants->get($name->value);

            if ($copy === null) {
                return null;
            }

            $copies[] = $copy;
        }

        return $copies === [] ? null : self::srcset($this->srcsetEntries($copies, $visibility));
    }

    /**
     * @param  array<string, int>  $entries  each file's URL, with its width
     */
    private static function srcset(array $entries): string
    {
        return implode(', ', array_map(fn (string $url, int $width): string => "{$url} {$width}w", array_keys($entries), $entries));
    }

    /**
     * The photo's own width and height, or its variant's when the upload's
     * were never recorded: a variant keeps the photo's shape, give or take a
     * pixel of rounding.
     *
     * @return array{0: ?int, 1: ?int}
     */
    private static function shape(MediaAsset $asset, MediaVariant $variant): array
    {
        return $asset->width !== null && $asset->height !== null
            ? [$asset->width, $asset->height]
            : [$variant->width, $variant->height];
    }

    /**
     * The context's slots (SIZES), each no wider than the widest file
     * offered — a photo is never drawn past its own pixels, however small it
     * was uploaded — nor than its height cap lets a photo of this shape be.
     */
    private static function sizes(PostImageContext $context, int $widest, ?int $width, ?int $height): string
    {
        $limits = ["{$widest}px"];
        $capVh = self::HEIGHT_CAPS[$context->value] ?? null;

        if ($capVh !== null && $width !== null && $height !== null && $width > 0 && $height > 0) {
            $limits[] = rtrim(rtrim(number_format($capVh * $width / $height, 2, '.', ''), '0'), '.').'vh';
        }

        $slots = [];

        foreach (self::SIZES[$context->value] as $media => $slot) {
            $slots[] = ltrim("{$media} min(".implode(', ', [...$slot, ...$limits]).')');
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
     * physical storage (isThere()) before being used: a social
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

        $variants = MediaVariant::byName($asset->variants);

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
        if (! $this->isThere(new MediaLocation($asset->disk, $asset->path))) {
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

        $smallest = $this->firstExistingOnDisk(MediaVariant::byName($asset->variants), $names);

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
            MediaVariant::byName($asset->variants),
            match ($context) {
                PostImageContext::Feed, PostImageContext::Drawer, PostImageContext::Overlay => [MediaVariantName::PostFeed1280, MediaVariantName::PostDetail1920, MediaVariantName::PostFeed640],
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

            if ($variant !== null && $this->isThere(new MediaLocation($variant->disk, $variant->path))) {
                return $variant;
            }
        }

        return null;
    }

    /**
     * Whether the file its row names is there. A cloud store is taken at the
     * row's word: asking it would be a request over the network each time a
     * post is opened, and a row is written only once its file is stored.
     */
    private function isThere(MediaLocation $location): bool
    {
        return $this->disks->isInTheCloud($location->disk) || $this->storage->exists($location);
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
     * The variants of $names the asset has, each width once. Two files of
     * one width — a small upload whose variants all keep its own size — are
     * one candidate: a srcset with a width twice is invalid, and a browser
     * may drop it whole. The first, the smaller variant, stands for both.
     *
     * @param  Collection<string, MediaVariant>  $variants
     * @param  list<MediaVariantName>  $names
     * @return list<MediaVariant>
     */
    private function offered(Collection $variants, array $names): array
    {
        $offered = [];
        $widths = [];

        foreach ($names as $name) {
            $variant = $variants->get($name->value);

            if ($variant === null || in_array($variant->width, $widths, true)) {
                continue;
            }

            $offered[] = $variant;
            $widths[] = $variant->width;
        }

        return $offered;
    }

    /**
     * Each variant, by its URL, with its width.
     *
     * @param  list<MediaVariant>  $variants
     * @return array<string, int>
     */
    private function srcsetEntries(array $variants, MediaVisibility $visibility): array
    {
        $entries = [];

        foreach ($variants as $variant) {
            $entries[$this->resolver->publicUrl(new MediaLocation($variant->disk, $variant->path), $visibility)] = $variant->width;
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
            PostImageContext::Feed, PostImageContext::Drawer, PostImageContext::Overlay => [
                MediaVariantName::PostFeed640,
                MediaVariantName::PostFeed960,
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
            // The 960 between the two: a phone at 3x draws the feed's picture
            // about 890 device pixels wide, where the 640 was too few and the
            // 1280 the next file. An asset made before the 960 offers the two.
            PostImageContext::Feed, PostImageContext::Drawer, PostImageContext::Overlay => [
                MediaVariantName::PostFeed640,
                MediaVariantName::PostFeed960,
                MediaVariantName::PostFeed1280,
            ],
            // From 640: a phone at 2x draws the post's page about 316px wide,
            // 632 device pixels, and the 1280 was the smallest file offered.
            PostImageContext::Standalone => [
                MediaVariantName::PostFeed640,
                MediaVariantName::PostFeed960,
                MediaVariantName::PostFeed1280,
                MediaVariantName::PostDetail1920,
            ],
            PostImageContext::Fullscreen => [
                MediaVariantName::PostDetail1920,
            ],
        };
    }
}
