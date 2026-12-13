<?php

namespace App\Actions\Follows;

use App\Exceptions\Follows\CannotFollowAuthorException;
use App\Exceptions\Follows\CannotFollowSelfException;
use App\Exceptions\Follows\FollowFeatureDisabledException;
use App\Models\Concerns\LocksUsersInOrder;
use App\Models\Follow;
use App\Models\User;
use App\Support\Engagement\SiteFacts;
use App\Support\Observability\DomainLogger;
use App\Support\Settings\ProjectSettingsManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class FollowAuthorAction
{
    use LocksUsersInOrder;

    public function __construct(
        private readonly ProjectSettingsManager $settings,
        private readonly DomainLogger $logger,
    ) {}

    public function handle(User $follower, User $author): void
    {
        if (! $this->settings->current()->featureFlag('show_follow_buttons')) {
            $this->logger->security('security.feature_disabled_action_attempted', [
                'feature' => 'show_follow_buttons',
                'action' => 'follow',
                'user_id' => $follower->id,
            ]);
            throw new FollowFeatureDisabledException;
        }

        if ($follower->id === $author->id) {
            throw new CannotFollowSelfException;
        }

        // Cheap pre-checks; the locked rows below are authoritative.
        if (! $follower->canFollow()) {
            throw CannotFollowAuthorException::followerNotAllowed();
        }

        if (! $author->canBeFollowed()) {
            throw CannotFollowAuthorException::authorNotViewable();
        }

        $created = DB::transaction(function () use ($follower, $author): bool {
            // Two-user operation: lock both rows one at a time in
            // ascending primary-key order (the uniform deterministic order
            // for user pairs, see docs/architecture/user-lifecycle.md),
            // then identify follower/target — never lock "follower first"
            // or "author first", which would deadlock against the
            // opposite pairing.
            $locked = $this->lockUsersInOrder((int) $follower->id, (int) $author->id);

            $lockedFollower = $locked->get($follower->id);
            $lockedAuthor = $locked->get($author->id);

            if ($lockedFollower === null || ! $lockedFollower->canFollow()) {
                throw CannotFollowAuthorException::followerNotAllowed();
            }

            if ($lockedAuthor === null || ! $lockedAuthor->canBeFollowed()) {
                throw CannotFollowAuthorException::authorNotViewable();
            }

            return Follow::query()->firstOrCreate([
                'follower_id' => $follower->id,
                'author_id' => $author->id,
            ])->wasRecentlyCreated;
        });

        $this->logger->info('follows.followed', ['user_id' => $follower->id, 'author_id' => $author->id]);

        // A follow where there was none: following again what is followed already is no new one.
        if ($created) {
            app(SiteFacts::class)->followed($follower, $author, CarbonImmutable::now());
        }
    }
}
