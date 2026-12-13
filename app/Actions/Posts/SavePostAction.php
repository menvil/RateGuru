<?php

namespace App\Actions\Posts;

use App\Exceptions\SavedPosts\CannotSavePostException;
use App\Exceptions\SavedPosts\SavedPostsDisabledException;
use App\Models\Concerns\LocksActorForWrite;
use App\Models\Post;
use App\Models\PostSave;
use App\Models\User;
use App\Support\Engagement\SiteFacts;
use App\Support\Observability\DomainLogger;
use App\Support\Settings\ProjectSettingsManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class SavePostAction
{
    use LocksActorForWrite;

    public function __construct(
        private readonly ProjectSettingsManager $settings,
        private readonly DomainLogger $logger,
    ) {}

    public function handle(User $user, Post $post): void
    {
        if (! $this->settings->current()->featureFlag('show_saved_posts')) {
            throw new SavedPostsDisabledException;
        }

        if (! $post->canBeSaved()) {
            throw CannotSavePostException::postNotViewable();
        }

        $postSave = DB::transaction(function () use ($user, $post): PostSave {
            // Lock order: Actor User -> Post -> PostSave. Saved posts are
            // private state: every living account (sanctions included) may
            // manage them, a Deleted tombstone may not — tombstoning removed its
            // rows and a stale request must never recreate them.
            $lockedActor = $this->lockActor($user);

            if ($lockedActor === null || ! $lockedActor->canAuthenticate()) {
                throw CannotSavePostException::userNotAllowed();
            }

            // The post pre-check also ran on a possibly stale instance;
            // re-read under lock so a save can never land on a post that
            // was author-deleted or hidden in between.
            $lockedPost = Post::withTrashed()
                ->whereKey($post->id)
                ->lockForUpdate()
                ->first();

            if ($lockedPost === null || ! $lockedPost->canBeSaved()) {
                throw CannotSavePostException::postNotViewable();
            }

            return PostSave::query()->firstOrCreate([
                'user_id' => $user->id,
                'post_id' => $post->id,
            ]);
        });

        if ($postSave->wasRecentlyCreated) {
            $this->logger->info('saved_posts.saved', ['user_id' => $user->id, 'post_id' => $post->id]);
            app(SiteFacts::class)->savedPost($user, $post, CarbonImmutable::now());
        }
    }
}
