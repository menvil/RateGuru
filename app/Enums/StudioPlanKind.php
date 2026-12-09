<?php

namespace App\Enums;

/**
 * What a plan publishes (docs/architecture/studio-plans.md): a post of its
 * own with its discussion and votes — a publication — or comments on a post
 * already published on the site, a Studio post or a member's — a boost.
 *
 * A boost holds no post of its own: no author, photo, texts, category, tags
 * or answers. Its post is the one it targets (`target_post_id`); its date is
 * the moment its comments start from.
 */
enum StudioPlanKind: string
{
    case Publication = 'publication';
    case Boost = 'boost';

    public function label(): string
    {
        return match ($this) {
            self::Publication => 'Publication',
            self::Boost => 'Comments',
        };
    }
}
