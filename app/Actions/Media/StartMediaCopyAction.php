<?php

namespace App\Actions\Media;

use App\Enums\MediaStoreProvider;
use App\Exceptions\Media\CannotManageMediaStoreException;
use App\Jobs\CopyMediaToStoreJob;
use App\Models\Concerns\LocksActorForWrite;
use App\Models\MediaStore;
use App\Models\MediaStoreCopy;
use App\Models\User;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Begins copying the site's media to a connected service, or back to this
 * server, in the background (CopyMediaToStoreJob). One at a time to a store.
 * Changes nothing visitors see. To the store the site keeps its media at, it
 * brings again what was stored at the one before.
 */
final class StartMediaCopyAction
{
    use LocksActorForWrite;

    public function __construct(
        private readonly ProjectSettingsManager $settings,
    ) {}

    /** @throws CannotManageMediaStoreException */
    public function handle(User $admin, MediaStoreProvider $to): MediaStoreCopy
    {
        return DB::transaction(function () use ($admin, $to): MediaStoreCopy {
            $actor = $this->lockActor($admin);

            if ($actor === null || ! Gate::forUser($actor)->allows('manage-project-settings')) {
                throw CannotManageMediaStoreException::becauseUserIsNotAllowed();
            }

            // Held against a choice being made and a second press.
            $from = MediaStoreProvider::tryFrom((string) $this->settings->lockedRow()->media_store) ?? MediaStoreProvider::Server;

            $latest = MediaStoreCopy::latestTo($to);

            if ($from === $to) {
                $from = $latest->source ?? throw CannotManageMediaStoreException::becauseOf("The site keeps its media at {$to->label()} already.");
            }

            if ($to !== MediaStoreProvider::Server && ! MediaStore::query()->where('provider', $to)->exists()) {
                throw CannotManageMediaStoreException::becauseOf("{$to->label()} is not connected.");
            }

            if ($latest?->isGoing() === true) {
                throw CannotManageMediaStoreException::becauseOf("The files are being copied to {$to->label()} already.");
            }

            return self::begin($from, $to, (int) $actor->id);
        });
    }

    /** Also what was stored at the store before while another was being chosen (ChooseMediaStoreAction). */
    public static function begin(MediaStoreProvider $from, MediaStoreProvider $to, int $actorId): MediaStoreCopy
    {
        $copy = MediaStoreCopy::query()->create(['source' => $from, 'target' => $to, 'requested_by_user_id' => $actorId, 'worked_at' => now()]);
        CopyMediaToStoreJob::dispatch((int) $copy->id)->afterCommit();

        return $copy;
    }
}
