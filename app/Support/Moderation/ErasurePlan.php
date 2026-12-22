<?php

namespace App\Support\Moderation;

/**
 * What erasing a post takes with it: the picture or video and every copy of
 * it the site knows, the posts that show one of them, and whoever has one as
 * their picture. Ids only, ascending: what is confirmed is compared with what
 * is there when it is done.
 */
final readonly class ErasurePlan
{
    /**
     * @param  list<int>  $assetIds
     * @param  list<int>  $postIds  the post itself among them
     * @param  list<int>  $avatarUserIds
     */
    public function __construct(
        public array $assetIds,
        public array $postIds,
        public array $avatarUserIds,
    ) {}

    /** What the confirmation holds the plan by. */
    public function signature(): string
    {
        return hash('sha256', (string) json_encode([$this->assetIds, $this->postIds, $this->avatarUserIds]));
    }
}
