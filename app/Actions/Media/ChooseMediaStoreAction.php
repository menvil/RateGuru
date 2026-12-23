<?php

namespace App\Actions\Media;

use App\Enums\MediaStoreProvider;
use App\Exceptions\Media\CannotManageMediaStoreException;
use App\Models\Concerns\LocksActorForWrite;
use App\Models\MediaStore;
use App\Models\User;
use App\Services\Media\MediaAddressLeads;
use App\Services\Media\MediaRowNames;
use App\Services\Media\MediaStoreComparison;
use App\Support\Settings\ProjectSettingsManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Has the site keep its media at a store from now on: whatever is uploaded
 * goes there, and every row means a file there (docs/architecture/media.md,
 * "Moving between stores"). Refused while the store lacks a file the rows
 * name or the media address leads elsewhere, either of which would blank
 * pictures on the site. What was uploaded between that question and the choice
 * is copied right after it.
 */
final class ChooseMediaStoreAction
{
    use LocksActorForWrite;

    public function __construct(
        private readonly ProjectSettingsManager $settings,
        private readonly MediaRowNames $names,
        private readonly MediaStoreComparison $comparison,
        private readonly MediaAddressLeads $address,
    ) {}

    /** @throws CannotManageMediaStoreException */
    public function handle(User $admin, MediaStoreProvider $to): void
    {
        DB::transaction(fn () => $this->allowed($admin));

        $from = $this->settings->current()->mediaStore() ?? MediaStoreProvider::Server;

        if ($from === $to) {
            throw CannotManageMediaStoreException::becauseOf("The site keeps its media at {$to->label()} already.");
        }

        $store = MediaStore::query()->where('provider', $to)->first();

        if ($to !== MediaStoreProvider::Server && $store === null) {
            throw CannotManageMediaStoreException::becauseOf("{$to->label()} is not connected.");
        }

        if ($to->hasACdnThatForgets() && ! isset($store?->readableCredentials()['cdn'])) {
            throw CannotManageMediaStoreException::becauseOf('Edit the connection first and add the zone and the token that clear Cloudflare’s cache: without them a hidden picture stays open at its address for up to a week.');
        }

        $address = $this->settings->current()->mediaUrl()
            ?? throw CannotManageMediaStoreException::becauseOf('Save a media address first: pictures of a store are served from it alone.');

        $left = $this->comparison->with($to);

        if (! $left->isNone()) {
            throw CannotManageMediaStoreException::becauseOf(($left->missing + $left->different)." of the site’s {$left->files} files aren’t at {$to->label()} yet. Copy them there first.");
        }

        if ($left->extra > 0) {
            throw CannotManageMediaStoreException::becauseOf("{$to->label()} has {$left->extra} files the site has no more, hidden or erased since they were copied. Copy again, which takes them away.");
        }

        if (! $this->address->to($to, $address)) {
            throw CannotManageMediaStoreException::becauseOf("{$address} doesn’t lead to {$to->label()}. Point its DNS record there first, and try again once it has spread.");
        }

        if ($from === MediaStoreProvider::Server) {
            // Rows name the store rather than this server's disks before the store is another one.
            $this->names->byStore();
        }

        DB::transaction(function () use ($admin, $from, $to): void {
            $actor = $this->allowed($admin);
            $row = $this->settings->lockedRow();

            if ($row->media_store !== $from->value || $this->names->left() > 0) {
                throw CannotManageMediaStoreException::becauseOf('Something was stored or chosen meanwhile. Try again.');
            }

            $row->forceFill(['media_store' => $to->value])->save();
            StartMediaCopyAction::begin($from, $to, (int) $actor->id);
        });

        $this->settings->flush();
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
