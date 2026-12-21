<?php

namespace App\Enums;

enum MediaVariantName: string
{
    case PostFeed640 = 'post_feed_640';
    // Between the two feed sizes: a phone at 2x or 3x draws the feed's
    // picture 600 to 1000 device pixels wide, where 640 was too few and 1280
    // nearly twice too many.
    case PostFeed960 = 'post_feed_960';
    case PostFeed1280 = 'post_feed_1280';
    case PostDetail1920 = 'post_detail_1920';
    case Avatar128 = 'avatar_128';
    case Avatar256 = 'avatar_256';
    // A medal's picture: its showcase size and twice it, for a screen that draws two pixels to one.
    case Medal96 = 'medal_96';
    case Medal192 = 'medal_192';
    case OpenGraph = 'open_graph';
    // A video's display renditions, below its master (at most 1080 on the
    // short side): what a feed plays on a phone, and on a slow connection.
    case Video720 = 'video_720';
    case Video480 = 'video_480';
    // The AVIF copy of each display variant, made where this PHP's GD can
    // write AVIF and kept only when it is smaller than the WebP it copies
    // (docs/architecture/media.md, "AVIF copies").
    case PostFeed640Avif = 'post_feed_640_avif';
    case PostFeed960Avif = 'post_feed_960_avif';
    case PostFeed1280Avif = 'post_feed_1280_avif';
    case PostDetail1920Avif = 'post_detail_1920_avif';
    case Avatar128Avif = 'avatar_128_avif';
    case Avatar256Avif = 'avatar_256_avif';
    case Medal96Avif = 'medal_96_avif';
    case Medal192Avif = 'medal_192_avif';

    /** The AVIF copy of this display variant; null for a variant that has none. */
    public function avif(): ?self
    {
        return match ($this) {
            self::PostFeed640 => self::PostFeed640Avif,
            self::PostFeed960 => self::PostFeed960Avif,
            self::PostFeed1280 => self::PostFeed1280Avif,
            self::PostDetail1920 => self::PostDetail1920Avif,
            self::Avatar128 => self::Avatar128Avif,
            self::Avatar256 => self::Avatar256Avif,
            self::Medal96 => self::Medal96Avif,
            self::Medal192 => self::Medal192Avif,
            default => null,
        };
    }
}
