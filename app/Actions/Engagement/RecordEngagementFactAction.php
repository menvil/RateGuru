<?php

namespace App\Actions\Engagement;

use App\Enums\EngagementFilter;
use App\Enums\EngagementSignal;
use App\Enums\UserRole;
use App\Jobs\Engagement\EvaluateEngagementJob;
use App\Models\EngagementBoard;
use App\Models\EngagementChallenge;
use App\Models\EngagementFact;
use App\Models\EngagementMedal;
use App\Models\EngagementQuest;
use App\Models\EngagementXpRule;
use App\Models\User;
use App\Support\Engagement\EngagementDay;
use App\Support\Engagement\EngagementSubject;
use App\Support\Engagement\StreakSettings;
use App\Support\Engagement\StreakTracker;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Throwable;

/**
 * Writes a fact to the journal Engagement reads (docs/architecture/engagement.md):
 * a member's, dated on their own day, or a guest's, kept under their browser
 * until an account signs up or in from it. One fact of a signal for one
 * subject: recording it again — a vote taken back and cast again, a job run
 * twice — writes nothing. A Persona or a member of staff has none.
 *
 * The screens call `record()` and `recordForGuest()` beside what the person
 * did: the fact is written once that is committed — never for something
 * rolled back — and a failure here is reported, never in their way.
 */
final class RecordEngagementFactAction
{
    /**
     * A member's fact, once the transaction it is called in commits; at once outside one.
     *
     * @param  array<string, string|int>  $filters  the details it carries, by EngagementFilter value
     */
    public function record(User $user, EngagementSignal $signal, EngagementSubject $subject, CarbonImmutable $at, ?int $value = null, array $filters = []): void
    {
        DB::afterCommit(function () use ($user, $signal, $subject, $at, $value, $filters): void {
            try {
                $this->forMember($user, $signal, $subject, $at, $value, $filters);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    /**
     * A guest's fact under their browser, once the transaction it is called in commits; at once outside one.
     *
     * @param  array<string, string|int>  $filters  the details it carries, by EngagementFilter value
     */
    public function recordForGuest(string $browserHash, EngagementSignal $signal, EngagementSubject $subject, CarbonImmutable $at, ?int $value = null, array $filters = []): void
    {
        DB::afterCommit(function () use ($browserHash, $signal, $subject, $at, $value, $filters): void {
            try {
                $this->forGuest($browserHash, $signal, $subject, $at, $value, $filters);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    /**
     * @param  array<string, string|int>  $filters
     * @return bool whether a new fact was written: false for one already there, for a Persona or staff, and for a deleted account
     */
    public function forMember(User $user, EngagementSignal $signal, EngagementSubject $subject, CarbonImmutable $at, ?int $value = null, array $filters = []): bool
    {
        // A deleted account is a member by role, and its facts went with it: none comes back. An account just made
        // carries no role until it is read again; the read below settles it.
        if (($user->role !== null && $user->role !== UserRole::User) || $user->anonymized_at !== null) {
            return false;
        }

        // Most facts recorded again — the day already active, a vote cast again — are there already: no lock for them.
        // A day is the account's as it is now, read again: a copy of it from before its zone changed names another.
        $known = $subject->isTheDay() ? EngagementSubject::day(EngagementDay::forUser(User::query()->find($user->getKey()) ?? $user, $at)) : $subject;

        if (EngagementFact::query()->where('owner', EngagementFact::ownerOfUser((int) $user->id))->where('signal', $signal->value)->where('subject', $known->key)->exists()) {
            return false;
        }

        return DB::transaction(function () use ($user, $signal, $subject, $at, $value, $filters): bool {
            // The account as it is now, held while the fact is written: a deletion committed meanwhile, through another
            // copy of the account, is seen, and one under way waits for the fact and then deletes it with the rest.
            $current = User::query()->whereKey($user->getKey())->sharedLock()->first();

            if ($current === null || $current->role !== UserRole::User || $current->anonymized_at !== null) {
                return false;
            }

            $day = EngagementDay::forUser($current, $at);

            return $this->write(EngagementFact::ownerOfUser((int) $current->id), (int) $current->id, $signal, $subject->isTheDay() ? EngagementSubject::day($day) : $subject, $at, $day, $value, $filters);
        });
    }

    /**
     * @param  string  $browserHash  the hash of the browser's visitor cookie (GameVisitorResolver)
     * @param  array<string, string|int>  $filters
     * @return bool whether a new fact was written
     */
    public function forGuest(string $browserHash, EngagementSignal $signal, EngagementSubject $subject, CarbonImmutable $at, ?int $value = null, array $filters = []): bool
    {
        if (! $signal->guestsToo()) {
            throw new LogicException("A guest has no [{$signal->value}] fact: only an account has.");
        }

        if (preg_match('/\A[0-9a-f]{64}\z/', $browserHash) !== 1) {
            throw new InvalidArgumentException('A browser is named by the SHA-256 of its visitor cookie.');
        }

        // In UTC until it is an account's: dated again in the account's zone then (ClaimGuestEngagementFactsAction).
        $day = EngagementDay::of($at, 'UTC');

        return $this->write(EngagementFact::ownerOfBrowser($browserHash), null, $signal, $subject->isTheDay() ? EngagementSubject::day($day) : $subject, $at, $day, $value, $filters);
    }

    /** @param  array<string, string|int>  $filters */
    private function write(string $owner, ?int $userId, EngagementSignal $signal, EngagementSubject $subject, CarbonImmutable $at, string $localDay, ?int $value, array $filters): bool
    {
        // One fact of a signal for a subject, however many requests race to write it.
        $written = EngagementFact::query()->insertOrIgnore(self::row($owner, $userId, $signal, $subject, $at, $localDay, $value, $filters)) === 1;

        // A member's new fact worth XP, or read by a medal, a quest, a board or a challenge's tasks, is looked at for them,
        // once what wrote it commits.
        if ($written && $userId !== null && (in_array($signal->value, EngagementXpRule::signals(), true) || in_array($signal->value, EngagementMedal::signals(), true) || in_array($signal->value, EngagementQuest::signals(), true) || in_array($signal->value, EngagementBoard::signals(), true) || in_array($signal->value, EngagementChallenge::signals(), true))) {
            EvaluateEngagementJob::dispatch($userId)->afterCommit();
        }

        // The first counted action of a member's day makes it a day of their streak.
        if ($written && $userId !== null && StreakSettings::current()->counts($signal)) {
            app(StreakTracker::class)->countDay($userId, $localDay, $at);
        }

        return $written;
    }

    /**
     * A member's fact written as the engine writes its own — a streak's day, a frozen one — dated on a day of theirs
     * already worked out, inside the caller's transaction, the member's row held.
     */
    public function writeForMember(int $userId, EngagementSignal $signal, EngagementSubject $subject, CarbonImmutable $at, string $localDay, ?int $value = null): bool
    {
        return $this->write(EngagementFact::ownerOfUser($userId), $userId, $signal, $subject, $at, $localDay, $value, []);
    }

    /**
     * A fact as the journal keeps it: the one row every writer of facts stores, the history brought in included
     * (BackfillWriter).
     *
     * @param  array<string, string|int>  $filters
     * @return array<string, mixed>
     */
    public static function row(string $owner, ?int $userId, EngagementSignal $signal, EngagementSubject $subject, CarbonImmutable $at, string $localDay, ?int $value, array $filters): array
    {
        $filters = self::filters($signal, $filters);

        return [
            'owner' => $owner,
            'user_id' => $userId,
            'signal' => $signal->value,
            'subject' => $subject->key,
            'occurred_at' => $at->utc(),
            'local_day' => $localDay,
            'value' => $value,
            'filters' => $filters === [] ? null : json_encode($filters, JSON_THROW_ON_ERROR),
            'created_at' => CarbonImmutable::now()->utc(),
        ];
    }

    /**
     * The details, each one the signal carries, as short strings in a fixed order: what every writer of facts
     * stores, the history brought in included (BackfillEngagementFactsAction).
     *
     * @param  array<string, string|int>  $filters
     * @return array<string, string>
     */
    public static function filters(EngagementSignal $signal, array $filters): array
    {
        $allowed = array_map(fn (EngagementFilter $filter): string => $filter->value, $signal->filters());
        $kept = [];

        foreach ($filters as $key => $value) {
            if (! in_array($key, $allowed, true)) {
                throw new InvalidArgumentException("A [{$signal->value}] fact carries no [{$key}].");
            }

            $value = (string) $value;

            if ($value === '' || mb_strlen($value) > 64) {
                throw new InvalidArgumentException("A fact's [{$key}] is 1 to 64 characters.");
            }

            $kept[$key] = $value;
        }

        ksort($kept);

        return $kept;
    }
}
