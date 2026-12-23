<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\MediaMirror;
use App\Models\User;
use App\Notifications\MediaCopyIncompleteNotification;
use App\Services\Media\MediaMirroring;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use RuntimeException;

/**
 * Keeps a whole copy of the site's media at every store beside the one it
 * keeps it at (docs/architecture/media.md, "Copies"), and tells the
 * administrators of one that has not been whole for days, once a week. Does
 * nothing on a site that has never chosen a store.
 */
final class MediaMirrorCommand extends Command
{
    /** Longer than the night's run at a copy takes, its listing and its last file with it. */
    private const int HELD_SECONDS = 2700;

    protected $signature = 'media:mirror
        {--whole : Compare each copy with every file of the site, not only what was stored since the last time}
        {--seconds=240 : No file is started after this many seconds for a copy; the next run goes on}';

    protected $description = 'Bring what the site stored to every copy of its media.';

    public function handle(MediaMirroring $mirroring): int
    {
        $seconds = max(1, (int) $this->option('seconds'));

        foreach ($mirroring->mirrors() as $mirror) {
            $lock = self::lockOf($mirror);

            if (! $lock->get()) {
                $this->line("{$mirror->provider->label()}: another run is at it.");

                continue;
            }

            try {
                $this->option('whole') ? $mirroring->compare($mirror, $seconds) : $mirroring->follow($mirror, $seconds);
            } finally {
                $lock->release();
            }

            $this->line("{$mirror->provider->label()}: ".($mirror->problem ?? ($mirror->missing > 0 ? "{$mirror->missing} files are missing." : 'has every file it was asked about.')));
            $this->tell($mirror);
        }

        return self::SUCCESS;
    }

    /** One run at a copy at a time: the night's comparison and the five minutes' following would bring a file twice. */
    private static function lockOf(MediaMirror $mirror): Lock
    {
        $store = Cache::store('database')->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The "database" cache store does not support locks.');
        }

        return $store->lock("media-mirror:{$mirror->provider->value}", self::HELD_SECONDS);
    }

    private function tell(MediaMirror $mirror): void
    {
        if (! $mirror->isLongIncomplete()) {
            // Whole again: the next time is told anew.
            $mirror->told_at === null || $mirror->update(['told_at' => null]);

            return;
        }

        if ($mirror->told_at?->gt(now()->subDays(MediaMirror::TELL_AGAIN_AFTER_DAYS)) === true) {
            return;
        }

        $administrators = User::query()->where('role', UserRole::Admin)->where('status', UserStatus::Active)->get()
            ->filter(fn (User $admin): bool => trim((string) $admin->email) !== '')
            ->unique('email');

        if ($administrators->isNotEmpty()) {
            Notification::send($administrators, new MediaCopyIncompleteNotification($mirror));
            $mirror->update(['told_at' => now()]);
        }
    }
}
