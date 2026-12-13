<?php

namespace App\Actions\Engagement;

use App\Models\EngagementMedalAward;
use App\Models\EngagementProfile;
use App\Models\User;
use App\Notifications\LevelReachedNotification;
use App\Notifications\MedalEarnedNotification;
use App\Notifications\MedalsSummaryNotification;
use App\Support\Engagement\EngagementMomentClaim;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A member's moment claimed as their page is shown (docs/architecture/engagement.md,
 * "On the site"): a new level first, the highest — two reached before, or one
 * reached since the page was read, are one moment of the highest, never a
 * step back; else the newest medal still had, at its highest tier; else the
 * medals told together. Its notices are held in the order of their ids — so
 * two claims at once, on two devices or tabs, wait for each other rather than
 * deadlock, and the second finds them read — and read with the moment, in its
 * transaction: a moment is never lost half claimed. A level below the
 * member's now says nothing new and is let go.
 */
final class ClaimEngagementMomentAction
{
    /** The notices a moment says. */
    public const array TYPES = [LevelReachedNotification::class, MedalEarnedNotification::class, MedalsSummaryNotification::class];

    /** How often a claim that met another's lock is tried again. */
    private const int ATTEMPTS = 3;

    public function handle(User $member): EngagementMomentClaim
    {
        return DB::transaction(function () use ($member): EngagementMomentClaim {
            /** @var Collection<int, DatabaseNotification> $unread */
            $unread = $member->unreadNotifications()->whereIn('type', self::TYPES)->reorder()->orderBy('id')->lockForUpdate()->get()
                ->sortByDesc(fn (DatabaseNotification $notice): string => $notice->created_at?->format('Y-m-d H:i:s.u').'|'.$notice->id)->values();
            $levels = $unread->where('type', LevelReachedNotification::class);
            $highest = (int) $levels->max(fn (DatabaseNotification $notice): int => (int) ($notice->data['level'] ?? 0));

            // A level below the member's now — its notice left unread while a higher one was read in the bell, or one
            // from before Engagement was switched off and on — says nothing new: let go without a word.
            if ($levels->isNotEmpty() && $highest < (int) EngagementProfile::query()->whereKey($member->id)->value('level')) {
                $this->read($member, $levels);
                $levels = collect();
            }

            if ($levels->isNotEmpty()) {
                $notice = $levels->sortByDesc(fn (DatabaseNotification $each): int => (int) ($each->data['level'] ?? 0))->first();

                return $this->claimed($member, $levels, $notice, 'level', ['level' => $highest]);
            }

            // The newest medal still had — one taken back since is never said — at the highest tier one count gave:
            // its tiers earned together are one moment.
            $held = EngagementMedalAward::query()->where('user_id', $member->id)->whereNull('revoked_at')->get(['medal_id', 'tier'])
                ->map(fn (EngagementMedalAward $award): string => $award->medal_id.'|'.$award->tier)->flip();
            $medals = $unread->where('type', MedalEarnedNotification::class)
                ->filter(fn (DatabaseNotification $notice): bool => $held->has(($notice->data['medal_id'] ?? 0).'|'.($notice->data['tier'] ?? 0)));
            $newest = $medals->first();

            if ($newest instanceof DatabaseNotification) {
                $same = $medals->filter(fn (DatabaseNotification $notice): bool => ($notice->data['medal_id'] ?? null) === ($newest->data['medal_id'] ?? null));
                $notice = $same->sortByDesc(fn (DatabaseNotification $each): int => (int) ($each->data['tier'] ?? 0))->first();

                return $this->claimed($member, $same, $notice, 'medal', ['medal' => (int) ($notice->data['medal_id'] ?? 0), 'tier' => (int) ($notice->data['tier'] ?? 0)]);
            }

            // The summaries not read yet are one moment, of all their medals.
            $summaries = $unread->where('type', MedalsSummaryNotification::class);

            return $summaries->isEmpty()
                ? new EngagementMomentClaim
                : $this->claimed($member, $summaries, $summaries->first(), 'medals', ['count' => (int) $summaries->sum(fn (DatabaseNotification $notice): int => (int) ($notice->data['count'] ?? 0))]);
        }, self::ATTEMPTS);
    }

    /**
     * The moment of a notice, its notices and those said with it read.
     *
     * @param  Collection<int, DatabaseNotification>  $notices
     * @param  array<string, int>  $what
     */
    private function claimed(User $member, Collection $notices, DatabaseNotification $notice, string $kind, array $what): EngagementMomentClaim
    {
        $this->read($member, $notices);

        return new EngagementMomentClaim((string) $notice->id, $kind, $what);
    }

    /** @param  Collection<int, DatabaseNotification>  $notices  held by this transaction, read in one write */
    private function read(User $member, Collection $notices): void
    {
        $member->notifications()->whereKey($notices->map(fn (DatabaseNotification $notice): string => (string) $notice->id)->values()->all())->update(['read_at' => now()]);
    }
}
