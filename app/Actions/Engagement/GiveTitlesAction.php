<?php

namespace App\Actions\Engagement;

use App\Enums\UserRole;
use App\Models\EngagementBoard;
use App\Models\EngagementBoardPeriod;
use App\Models\EngagementBoardPlace;
use App\Models\EngagementMedalAward;
use App\Models\EngagementProfile;
use App\Models\EngagementTitle;
use App\Models\EngagementTitleHolder;
use App\Models\User;
use App\Notifications\TitleUnlockedNotification;
use App\Support\Engagement\EngagementOnSite;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Titles unlocked (docs/architecture/engagement.md, "Titles"): a member's by
 * a medal or a tier of one, and by a site level, as their facts are evaluated;
 * and a leaderboard's places at a close — a holder title passing to the
 * period's winners from whoever held it, off their name where they showed it.
 * A member told in the bell, while members see Engagement.
 */
final class GiveTitlesAction
{
    /** @return int the titles a member unlocked now */
    public function handle(User $user, CarbonImmutable $now): int
    {
        if ($user->role !== UserRole::User || $user->anonymized_at !== null) {
            return 0;
        }

        $titles = EngagementTitle::query()->active()->get()
            ->filter(fn (EngagementTitle $title): bool => in_array($title->unlock['type'] ?? null, [EngagementTitle::BY_MEDAL, EngagementTitle::BY_LEVEL], true));

        if ($titles->isEmpty()) {
            return 0;
        }

        $held = EngagementTitleHolder::query()->where('user_id', $user->id)->pluck('title_id')->all();
        $level = (int) (EngagementProfile::query()->whereKey($user->id)->value('level') ?? 1);
        // The member's medals are read only where a title asks for one.
        $tiers = $titles->contains(fn (EngagementTitle $title): bool => $title->unlock['type'] === EngagementTitle::BY_MEDAL)
            ? EngagementMedalAward::query()->where('user_id', $user->id)->whereNull('revoked_at')
                ->join('engagement_medals', 'engagement_medals.id', '=', 'engagement_medal_awards.medal_id')
                ->get(['engagement_medals.key', 'engagement_medal_awards.tier'])
                ->groupBy('key')->map(fn ($awards): int => (int) $awards->max('tier'))
            : collect();
        $given = 0;

        foreach ($titles as $title) {
            if (in_array($title->id, $held, true)) {
                continue;
            }

            $unlock = $title->unlock;
            $met = match ($unlock['type']) {
                EngagementTitle::BY_LEVEL => $level >= (int) ($unlock['level'] ?? PHP_INT_MAX),
                default => $tiers->has((string) ($unlock['medal'] ?? '')) && $tiers[(string) $unlock['medal']] >= (int) ($unlock['tier'] ?? 0),
            };

            if ($met && $this->give($user, $title, $now)) {
                $given++;
            }
        }

        return $given;
    }

    /**
     * The titles a board's closed period unlocks: places 1 to the title's, each given it — a holder title taken from
     * whoever held it before and is not among them, and off their name.
     */
    public function forPlaces(EngagementBoard $board, string $period, CarbonImmutable $now): void
    {
        // A holder title follows the latest period closed: an earlier one told late gives its places, not the title.
        $latest = $period >= (string) EngagementBoardPeriod::query()->where('board_id', $board->id)->max('period');

        $titles = EngagementTitle::query()->active()->get()
            ->filter(fn (EngagementTitle $title): bool => ($title->unlock['type'] ?? null) === EngagementTitle::BY_PLACE && ($title->unlock['board'] ?? null) === $board->key);

        foreach ($titles as $title) {
            $winners = EngagementBoardPlace::query()->where('board_id', $board->id)->where('period', $period)
                ->where('place', '<=', max(1, (int) ($title->unlock['place'] ?? 1)))->pluck('user_id')->map(fn (mixed $id): int => (int) $id)->all();
            if ($title->kind === EngagementTitle::HOLDER && ! $latest) {
                continue;
            }

            $users = User::query()->whereKey($winners)->get();

            foreach ($users as $user) {
                $this->give($user, $title, $now);
            }

            if ($title->kind === EngagementTitle::HOLDER && $winners !== []) {
                DB::transaction(function () use ($title, $winners, $now): void {
                    $losers = EngagementTitleHolder::query()->where('title_id', $title->id)->whereNull('lost_at')->whereNotIn('user_id', $winners)->pluck('user_id');
                    EngagementTitleHolder::query()->where('title_id', $title->id)->whereIn('user_id', $losers)->update(['lost_at' => $now->utc(), 'updated_at' => $now->utc()]);
                    User::query()->whereKey($losers)->where('shown_title_id', $title->id)->update(['shown_title_id' => null]);
                });
            }
        }
    }

    /**
     * A title just switched on, given to the members who already meet it — a medal's or a level's — without a word
     * each, as medals from before are given. A place's is given at the next close.
     */
    public function toThoseWhoMeet(EngagementTitle $title, CarbonImmutable $now): void
    {
        $unlock = $title->unlock;
        $members = match ($unlock['type'] ?? null) {
            EngagementTitle::BY_LEVEL => EngagementProfile::query()->where('level', '>=', (int) ($unlock['level'] ?? PHP_INT_MAX))->select('user_id'),
            EngagementTitle::BY_MEDAL => EngagementMedalAward::query()->whereNull('revoked_at')->where('tier', '>=', (int) ($unlock['tier'] ?? 0))
                ->whereHas('medal', fn ($medal) => $medal->where('key', (string) ($unlock['medal'] ?? '')))->select('user_id')->distinct(),
            default => null,
        };

        $members?->toBase()->orderBy('user_id')->chunk(1000, function ($rows) use ($title, $now): void {
            $ids = User::query()->whereKey($rows->pluck('user_id'))->where('role', UserRole::User->value)->whereNull('anonymized_at')->pluck('id');
            EngagementTitleHolder::query()->insertOrIgnore($ids->map(fn (int $id): array => [
                'title_id' => $title->id, 'user_id' => $id, 'unlocked_at' => $now->utc(), 'created_at' => $now->utc(), 'updated_at' => $now->utc(),
            ])->all());
        });
    }

    /** A title given a member — again, for a holder title they had lost — and told. */
    private function give(User $user, EngagementTitle $title, CarbonImmutable $now): bool
    {
        if ($user->role !== UserRole::User || $user->anonymized_at !== null) {
            return false;
        }

        $given = EngagementTitleHolder::query()->insertOrIgnore([
            'title_id' => $title->id, 'user_id' => $user->id, 'unlocked_at' => $now->utc(), 'created_at' => $now->utc(), 'updated_at' => $now->utc(),
        ]) === 1 || EngagementTitleHolder::query()->where('title_id', $title->id)->where('user_id', $user->id)->whereNotNull('lost_at')
            ->update(['lost_at' => null, 'unlocked_at' => $now->utc(), 'updated_at' => $now->utc()]) === 1;

        if ($given && app(EngagementOnSite::class)->isOn()) {
            $user->notify(new TitleUnlockedNotification((int) $title->id));
        }

        return $given;
    }
}
