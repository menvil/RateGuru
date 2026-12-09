<?php

namespace App\Data\Studio;

use App\Enums\StudioDiscussionGenerationMode;
use App\Enums\StudioThreadMood;

/**
 * Everything an administrator asks a thread generation for, and nothing
 * more: what to write, at the plan's version the editor was drawn from, and —
 *
 * - for a whole thread: how many comments, and the mood when one is pinned
 *   (drawn at random otherwise). Which Persona writes which comment is the
 *   code's to decide, never the administrator's;
 * - for one comment written again: that comment — on the post or a reply.
 *   Its author writes it again, so no Persona is chosen.
 *
 * Nothing here is checked; RequestStudioDiscussionGenerationAction does.
 */
final readonly class StudioDiscussionGenerationData
{
    public function __construct(
        public StudioDiscussionGenerationMode $mode,
        public int $expectedLockVersion,
        public ?int $targetNodeId = null,
        public int $commentCount = 0,
        public ?StudioThreadMood $mood = null,
    ) {}

    /**
     * Keyed as the editor's fields and its validation are.
     *
     * @return array{mode: string, expectedLockVersion: int, targetNodeId: int|null, commentCount: int, mood: string|null}
     */
    public function toArray(): array
    {
        return [
            'mode' => $this->mode->value,
            'expectedLockVersion' => $this->expectedLockVersion,
            'targetNodeId' => $this->targetNodeId,
            'commentCount' => $this->commentCount,
            'mood' => $this->mood?->value,
        ];
    }
}
