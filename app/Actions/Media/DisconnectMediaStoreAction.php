<?php

namespace App\Actions\Media;

use App\Enums\MediaStoreProvider;
use App\Exceptions\Media\CannotManageMediaStoreException;
use App\Models\Concerns\LocksActorForWrite;
use App\Models\MediaMirror;
use App\Models\MediaStore;
use App\Models\User;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Forgets a cloud service and its keys. The files there are left as they are.
 * Refused while the site keeps its media at it.
 */
final class DisconnectMediaStoreAction
{
    use LocksActorForWrite;

    public function __construct(
        private readonly ProjectSettingsManager $settings,
    ) {}

    /** @throws CannotManageMediaStoreException */
    public function handle(User $admin, MediaStoreProvider $provider): void
    {
        DB::transaction(function () use ($admin, $provider): void {
            $actor = $this->lockActor($admin);

            if ($actor === null || ! Gate::forUser($actor)->allows('manage-project-settings')) {
                throw CannotManageMediaStoreException::becauseUserIsNotAllowed();
            }

            if ($this->settings->lockedRow()->media_store === $provider->value) {
                throw CannotManageMediaStoreException::becauseMediaIsThere($provider->label());
            }

            MediaStore::query()->where('provider', $provider)->delete();
            MediaMirror::query()->where('provider', $provider)->delete();
        });

        $this->settings->flush();
    }
}
