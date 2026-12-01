<?php

use App\Actions\Moderation\RateMediaContentAction;
use App\Enums\ContentRating;
use App\Enums\ContentRatingSource;
use App\Exceptions\Moderation\CannotModeratePostException;
use App\Models\MediaAsset;
use App\Models\ModerationLog;
use App\Models\User;

/**
 * A moderator's word on a picture: SFW or NSFW only, from whoever may
 * moderate content, set over the classifiers' and written to the log.
 */
it('refuses whoever may not moderate content, setting and logging nothing', function () {
    $asset = MediaAsset::factory()->create();

    expect(fn () => app(RateMediaContentAction::class)->handle(User::factory()->create(), $asset, ContentRating::Nsfw))
        ->toThrow(CannotModeratePostException::class);

    expect($asset->refresh()->content_rating)->toBe(ContentRating::Unknown)
        ->and(ModerationLog::query()->count())->toBe(0);
});

it('takes SFW or NSFW only: a person never leaves a picture unknown', function () {
    expect(fn () => app(RateMediaContentAction::class)->handle(User::factory()->moderator()->create(), MediaAsset::factory()->create(), ContentRating::Unknown))
        ->toThrow(InvalidArgumentException::class);
});

it('sets a moderator\'s rating over the classifiers\', and logs what it was', function () {
    $moderator = User::factory()->moderator()->create();
    $asset = MediaAsset::factory()->create(['content_rating' => ContentRating::Nsfw, 'content_rating_source' => ContentRatingSource::Auto]);

    app(RateMediaContentAction::class)->handle($moderator, $asset, ContentRating::Sfw);

    expect($asset->refresh()->content_rating)->toBe(ContentRating::Sfw)
        ->and($asset->content_rating_source)->toBe(ContentRatingSource::Moderator)
        ->and(ModerationLog::query()->sole())
        ->moderator_id->toBe($moderator->id)
        ->metadata->toBe(['from_rating' => 'nsfw', 'from_source' => 'auto', 'to_rating' => 'sfw']);
});
