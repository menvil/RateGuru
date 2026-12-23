<?php

namespace App\Actions\Media;

use App\Enums\MediaStoreProvider;
use App\Exceptions\Media\CannotManageMediaStoreException;
use App\Models\Concerns\LocksActorForWrite;
use App\Models\MediaStore;
use App\Models\User;
use App\Services\Media\MediaStoreProbe;
use App\Support\Media\MediaStoreDraft;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Connects a cloud service the site can keep its media at, or replaces what
 * it is connected with — tried first (MediaStoreProbe), outside any
 * transaction, then kept with its keys encrypted. Connecting moves nothing
 * and changes nothing visitors see.
 */
final class SaveMediaStoreAction
{
    use LocksActorForWrite;

    public function __construct(
        private readonly MediaStoreProbe $probe,
        private readonly ProjectSettingsManager $settings,
    ) {}

    /**
     * @param  int  $lockVersion  the version the draft was drawn from; 0 for a service not connected yet
     *
     * @throws CannotManageMediaStoreException
     */
    public function handle(User $admin, MediaStoreProvider $provider, MediaStoreDraft $draft, int $lockVersion): MediaStore
    {
        // Asked before anything typed is sent anywhere, and again once it is saved.
        DB::transaction(fn () => $this->allowed($admin));

        $before = MediaStore::query()->where('provider', $provider)->first();
        $store = $this->filled($provider, $draft, $before);

        if (($problem = $this->probe->problem($store)) !== null) {
            throw CannotManageMediaStoreException::becauseOf($problem);
        }

        return DB::transaction(function () use ($admin, $provider, $store, $lockVersion): MediaStore {
            $actor = $this->allowed($admin);
            // The settings' row first: whoever chooses a store holds it too.
            $settings = $this->settings->lockedRow();
            $row = MediaStore::query()->where('provider', $provider)->lockForUpdate()->first();

            if (($row->lock_version ?? 0) !== $lockVersion) {
                throw CannotManageMediaStoreException::becauseItChanged();
            }

            if ($row !== null && $settings->media_store === $provider->value
                && [$row->endpoint, $row->public_bucket, $row->private_bucket] !== [$store->endpoint, $store->public_bucket, $store->private_bucket]) {
                throw CannotManageMediaStoreException::becauseMediaIsThere($provider->label());
            }

            $row ??= new MediaStore(['provider' => $provider]);

            if ($row->exists && $row->readableCredentials() === null) {
                // Forgotten as it was read: the save compares the old keys with the new, and unreadable ones can't be compared.
                $row->setRawAttributes(['credentials' => null] + $row->getAttributes(), true);
            }

            $row->forceFill([
                'endpoint' => $store->endpoint,
                'public_bucket' => $store->public_bucket,
                'private_bucket' => $store->private_bucket,
                'credentials' => $store->credentials,
                'checked_at' => now(),
                'updated_by_user_id' => $actor->id,
                // A service disconnected and connected again never counts from where a form still open was drawn.
                'lock_version' => $row->exists ? $lockVersion + 1 : now()->getTimestamp(),
            ])->save();

            return $row;
        });
    }

    private function filled(MediaStoreProvider $provider, MediaStoreDraft $draft, ?MediaStore $before): MediaStore
    {
        $kept = $before?->readableCredentials();
        $public = ['key' => trim($draft->publicKey), 'secret' => trim($draft->publicSecret) ?: ($kept['public']['secret'] ?? '')];
        $private = $provider->hasAKeyForEachPlace()
            ? ['key' => trim($draft->privateKey), 'secret' => trim($draft->privateSecret) ?: ($kept['private']['secret'] ?? '')]
            : $public;

        if ($public['secret'] === '' || $private['secret'] === '') {
            throw CannotManageMediaStoreException::becauseOf('Enter the secret.');
        }

        return new MediaStore([
            'provider' => $provider,
            'endpoint' => $provider->endpoint($draft->endpoint) ?? throw CannotManageMediaStoreException::becauseOf("This is not an endpoint of {$provider->label()}."),
            'public_bucket' => trim($draft->publicBucket),
            'private_bucket' => trim($draft->privateBucket),
            'credentials' => ['public' => $public, 'private' => $private],
        ]);
    }

    private function allowed(User $admin): User
    {
        $actor = $this->lockActor($admin);

        if ($actor === null || ! Gate::forUser($actor)->allows('manage-project-settings')) {
            throw CannotManageMediaStoreException::becauseUserIsNotAllowed();
        }

        return $actor;
    }
}
