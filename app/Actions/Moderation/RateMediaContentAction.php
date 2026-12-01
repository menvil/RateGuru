<?php

namespace App\Actions\Moderation;

use App\Actions\Media\SetMediaContentRatingAction;
use App\Enums\ContentRating;
use App\Enums\ContentRatingSource;
use App\Enums\ModerationActionType;
use App\Exceptions\Moderation\CannotModeratePostException;
use App\Models\MediaAsset;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A moderator's word on whether a picture is SFW or NSFW, from wherever it is
 * given (the post viewer, Content Studio): set on the picture and every post
 * showing it as the moderator's, which the classifiers never change, and
 * written to the moderation log with what it was before.
 */
final class RateMediaContentAction
{
    public function __construct(
        private readonly SetMediaContentRatingAction $setRating,
        private readonly CreateModerationLogAction $createModerationLog,
    ) {}

    /**
     * @throws CannotModeratePostException when the user may not moderate content
     * @throws InvalidArgumentException for a rating a moderator does not give
     */
    public function handle(User $moderator, MediaAsset $asset, ContentRating $rating): void
    {
        if (! in_array($rating, ContentRating::moderatorChoices(), true)) {
            throw new InvalidArgumentException("A moderator rates a picture SFW or NSFW, not {$rating->value}.");
        }

        if (! $moderator->can('moderate-content')) {
            throw CannotModeratePostException::becauseUserIsNotAllowed();
        }

        DB::transaction(function () use ($moderator, $asset, $rating): void {
            $before = MediaAsset::withTrashed()->whereKey($asset->id)->lockForUpdate()->first();

            if ($before === null) {
                return;
            }

            $this->setRating->handle($asset, $rating, ContentRatingSource::Moderator);

            $this->createModerationLog->handle(
                moderator: $moderator,
                action: ModerationActionType::RateContent,
                target: $asset,
                metadata: [
                    'from_rating' => $before->content_rating->value,
                    'from_source' => $before->content_rating_source?->value,
                    'to_rating' => $rating->value,
                ],
            );
        });
    }
}
