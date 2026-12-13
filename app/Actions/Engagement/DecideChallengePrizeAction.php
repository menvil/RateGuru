<?php

namespace App\Actions\Engagement;

use App\Actions\Engagement\Concerns\LocksEngagementAdministrator;
use App\Enums\UserRole;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Models\EngagementChallengeCode;
use App\Models\EngagementChallengeEntry;
use App\Models\User;
use App\Notifications\ChallengeCompletedNotification;
use App\Notifications\ChallengePrizeGivenNotification;
use App\Notifications\ChallengePrizeRefusedNotification;
use App\Support\Engagement\EngagementOnSite;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * An administrator decides a member's challenge prize waiting for a check
 * (docs/admin/engagement.md, "Challenges"): given — the code typed, or the
 * oldest of those loaded ahead, theirs alone, told in the bell and by email —
 * or refused with a reason, the prize back in the challenge: to the first who
 * did it once the prizes had run out, or to whoever does it next.
 * Each decided once, by whom and when kept on the entry.
 */
final class DecideChallengePrizeAction
{
    use LocksEngagementAdministrator;

    /** The shortest and the longest reason for a refusal. */
    public const int LEAST_REASON = 5;

    public const int MOST_REASON = 500;

    /** @throws CannotManageEngagementException */
    public function give(User $admin, EngagementChallengeEntry $entry, ?string $typed = null): EngagementChallengeEntry
    {
        $typed = trim((string) $typed);

        if (mb_strlen($typed) > EngagementChallengeCode::MOST_LENGTH) {
            throw CannotManageEngagementException::because('A code or link is at most '.EngagementChallengeCode::MOST_LENGTH.' characters.');
        }

        return DB::transaction(function () use ($admin, $entry, $typed): EngagementChallengeEntry {
            [$current, $member] = $this->waiting($admin, $entry);
            $now = CarbonImmutable::now()->utc();
            $code = $typed !== '' ? $this->typed($current, $typed, $now) : $this->next($current, $now);

            $current->forceFill(['prize' => EngagementChallengeEntry::APPROVED, 'decided_at' => $now, 'decided_by_user_id' => $admin->id, 'decision_reason' => null])->save();
            // Told once it commits: the code is theirs then, and the mail queued with it.
            DB::afterCommit(fn () => $member->notify(new ChallengePrizeGivenNotification((int) $current->challenge_id)));

            return $current->setRelation('code', $code);
        });
    }

    /** A code typed as it is given: one never loaded nor given before, anywhere. */
    private function typed(EngagementChallengeEntry $entry, string $typed, CarbonImmutable $now): EngagementChallengeCode
    {
        if (EngagementChallengeCode::query()->where('fingerprint', EngagementChallengeCode::fingerprint($typed))->exists()) {
            throw CannotManageEngagementException::because('This code was loaded or given already: give it from the loaded ones, or type another.');
        }

        return EngagementChallengeCode::query()->create([
            'challenge_id' => $entry->challenge_id, 'code' => $typed, 'fingerprint' => EngagementChallengeCode::fingerprint($typed),
            'entry_id' => $entry->id, 'given_at' => $now,
        ]);
    }

    /**
     * The oldest code left on the entry's challenge, taken by a write that holds only while it is still left: two
     * prizes given at once take two codes, neither waiting for the other.
     */
    private function next(EngagementChallengeEntry $entry, CarbonImmutable $now): EngagementChallengeCode
    {
        do {
            $candidates = EngagementChallengeCode::query()->where('challenge_id', $entry->challenge_id)->whereNull('given_at')->orderBy('id')->limit(10)->pluck('id');

            foreach ($candidates as $id) {
                if (EngagementChallengeCode::query()->whereKey($id)->whereNull('given_at')->update(['entry_id' => $entry->id, 'given_at' => $now, 'updated_at' => $now]) === 1) {
                    return EngagementChallengeCode::query()->findOrFail($id);
                }
            }
        } while ($candidates->isNotEmpty());

        throw CannotManageEngagementException::because('No codes are left for this challenge: paste one to give.');
    }

    /** @throws CannotManageEngagementException */
    public function refuse(User $admin, EngagementChallengeEntry $entry, string $reason): EngagementChallengeEntry
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < self::LEAST_REASON || mb_strlen($reason) > self::MOST_REASON) {
            throw CannotManageEngagementException::because('Say why, in '.self::LEAST_REASON.' to '.self::MOST_REASON.' characters.');
        }

        return DB::transaction(function () use ($admin, $entry, $reason): EngagementChallengeEntry {
            [$current, $member] = $this->waiting($admin, $entry);
            $current->forceFill(['prize' => EngagementChallengeEntry::REJECTED, 'decided_at' => CarbonImmutable::now()->utc(), 'decided_by_user_id' => $admin->id, 'decision_reason' => $reason])->save();

            if (app(EngagementOnSite::class)->isOn()) {
                DB::afterCommit(fn () => $member->notify(new ChallengePrizeRefusedNotification((int) $current->challenge_id)));
            }

            // The prize goes back to the challenge: to the first member who did it once the prizes had run out, if one
            // did — their prize waits for a check now — and otherwise to whoever does it next.
            $next = EngagementChallengeEntry::query()->where('challenge_id', $current->challenge_id)->where('prize', EngagementChallengeEntry::MISSED)
                ->orderBy('completed_at')->orderBy('id')->lockForUpdate()->first();

            if ($next !== null) {
                $next->forceFill(['prize' => EngagementChallengeEntry::IN_REVIEW])->save();
                $nextMember = User::query()->find($next->user_id);

                if ($nextMember !== null && app(EngagementOnSite::class)->isOn()) {
                    DB::afterCommit(fn () => $nextMember->notify(new ChallengeCompletedNotification((int) $next->challenge_id, EngagementChallengeEntry::IN_REVIEW)));
                }
            }

            return $current;
        });
    }

    /**
     * The entry as it is now, held, its prize still waiting, and its member still one.
     *
     * @return array{0: EngagementChallengeEntry, 1: User}
     *
     * @throws CannotManageEngagementException
     */
    private function waiting(User $admin, EngagementChallengeEntry $entry): array
    {
        $this->lockAdministrator($admin);
        $current = EngagementChallengeEntry::query()->lockForUpdate()->find($entry->id);

        if ($current === null || $current->prize !== EngagementChallengeEntry::IN_REVIEW) {
            throw CannotManageEngagementException::because('This prize was decided meanwhile, or its account deleted.');
        }

        $member = User::query()->find($current->user_id);

        if ($member === null || $member->role !== UserRole::User || $member->anonymized_at !== null) {
            throw CannotManageEngagementException::because('This account is no longer a member’s.');
        }

        return [$current, $member];
    }
}
