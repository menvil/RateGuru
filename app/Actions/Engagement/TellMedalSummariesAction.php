<?php

namespace App\Actions\Engagement;

use App\Enums\UserRole;
use App\Models\EngagementMedalAward;
use App\Models\User;
use App\Notifications\MedalsSummaryNotification;
use App\Support\Engagement\EngagementOnSite;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The medals members were given without a word each, told together
 * (docs/architecture/engagement.md, "On the site"): those given for what a
 * member had already done when a medal was switched on, and those given while
 * members did not see Engagement — one notice a member, for all their medals
 * not told yet, once the last of them is a few minutes old, so a run of medals
 * switched on one after another is one notice. Nothing while Engagement is
 * off: the launch's own summary waits for it.
 */
final class TellMedalSummariesAction
{
    /** How long the newest medal not told yet waits, so the ones switched on with it come in the same notice. */
    public const int SETTLE_MINUTES = 5;

    private const int MEMBERS_AT_A_TIME = 200;

    public function __construct(private readonly EngagementOnSite $onSite) {}

    /** @return int the members told */
    public function handle(CarbonImmutable $now): int
    {
        if (! $this->onSite->isOn()) {
            return 0;
        }

        $told = 0;
        $settled = $now->subMinutes(self::SETTLE_MINUTES)->utc();
        // Members' awards only: one of an account that is no longer a member's is never told, nor read again.
        $userIds = EngagementMedalAward::query()->whereNull('notified_at')->whereNull('revoked_at')
            ->whereIn('user_id', User::query()->select('id')->where('role', UserRole::User->value)->whereNull('anonymized_at'))
            ->distinct()->orderBy('user_id')->pluck('user_id')->map(fn (mixed $id): int => (int) $id)->all();

        foreach (array_chunk($userIds, self::MEMBERS_AT_A_TIME) as $batch) {
            foreach (User::query()->whereKey($batch)->where('role', UserRole::User->value)->whereNull('anonymized_at')->get() as $user) {
                // A member whose notice cannot be written is reported and told on a later run; the others are told now.
                try {
                    $told += $this->tell($user, $settled, $now) ? 1 : 0;
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        }

        return $told;
    }

    /** Where a member's medals are: their profile's Medals tab, or their journey for an account with no name yet. */
    public static function medalsUrl(User $user): string
    {
        return filled($user->username) ? route('profile.show', ['username' => $user->username, 'tab' => 'medals']) : route('account.journey');
    }

    private function tell(User $user, CarbonImmutable $settled, CarbonImmutable $now): bool
    {
        return DB::transaction(function () use ($user, $settled, $now): bool {
            $awards = EngagementMedalAward::query()->where('user_id', $user->id)->whereNull('notified_at')->whereNull('revoked_at')->lockForUpdate()->get(['id', 'medal_id', 'awarded_at']);

            // Still coming in: told on a later run, all together.
            if ($awards->isEmpty() || $awards->max('awarded_at')?->greaterThan($settled)) {
                return false;
            }

            // Medals, not awards: a medal's tiers or weeks given together are one of them. The notice is written with the
            // awards marked told, so one that cannot be written leaves them to be told again.
            $user->notify(new MedalsSummaryNotification(array_values($awards->pluck('medal_id')->map(fn (mixed $id): int => (int) $id)->unique()->sort()->all()), self::medalsUrl($user)));
            EngagementMedalAward::query()->whereKey($awards->pluck('id'))->update(['notified_at' => $now->utc()]);

            return true;
        });
    }
}
