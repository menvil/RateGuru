<?php

namespace App\Enums;

enum PostImageContext: string
{
    case Feed = 'feed';
    // The post's panel beside the feed, in its own column.
    case Drawer = 'drawer';
    // The same panel opened over the page: from a profile or the saved posts,
    // or on the feed when posts open in an overlay. Wider than the column.
    case Overlay = 'overlay';
    case Standalone = 'standalone';
    case Fullscreen = 'fullscreen';
}
