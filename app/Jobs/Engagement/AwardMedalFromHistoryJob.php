<?php

namespace App\Jobs\Engagement;

use App\Actions\Engagement\AwardMedalsAction;
use App\Enums\UserRole;
use App\Models\EngagementFact;
use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * A medal just switched on, given to the members whose history already earns
 * it (docs/architecture/engagement.md, "Medals"): the members with facts of a
 * signal it reads — every member, where one with none meets it — a batch at a time, each award marked as from history so
 * nobody is told of it alone — a summary tells them later.
 */
final class AwardMedalFromHistoryJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Inside the default connection's retry window (90 s) with a margin; a batch is a few hundred members. */
    public int $timeout = 60;

    public bool $failOnTimeout = true;

    private const int BATCH = 200;

    /** Where the run a medal's history was last asked for is kept: an earlier one stops at its next batch. */
    private const string RUN_KEY = 'engagement.medal_history_run.';

    public function __construct(public readonly int $medalId, public readonly int $afterUserId = 0, public readonly string $run = '') {}

    /** How long a run is taken as running past its latest batch: one that died lets go of its medal after it. */
    private const int RUN_HELD_FOR = 3600;

    /** Asks for a medal's history from the first member, once what asks commits: a run asked for before stops. */
    public static function start(int $medalId): void
    {
        $run = (string) Str::uuid();
        self::owning($medalId, fn () => Cache::put(self::RUN_KEY.$medalId, $run, self::RUN_HELD_FOR));
        self::dispatch($medalId, 0, $run)->afterCommit();
    }

    /**
     * The medal's run read and written under one lock, by start() and by a run going on or over: a run asked for
     * between a batch's look and its write is never written over, nor let go of, by the run it replaced.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $then
     * @return TResult
     */
    private static function owning(int $medalId, Closure $then): mixed
    {
        return Cache::lock(self::RUN_KEY.$medalId.'.lock', 10)->block(5, $then);
    }

    /** Whether a run of the medal's history is under way: from when it is asked for until its last batch. */
    public static function running(int $medalId): bool
    {
        return Cache::has(self::RUN_KEY.$medalId);
    }

    public function handle(AwardMedalsAction $medals): void
    {
        $medal = EngagementMedal::query()->find($this->medalId);
        $latest = Cache::get(self::RUN_KEY.$this->medalId);

        // A save since asked again: this run gives way to that one.
        if ($this->run !== '' && $latest !== null && $latest !== $this->run) {
            return;
        }

        if ($medal === null || $medal->status !== EngagementMedal::ACTIVE || $medal->byHand()) {
            $this->finish();

            return;
        }

        // The members with facts of a signal it reads — or every member, where a member with none meets it.
        $lowest = $medal->type === EngagementMedal::TIERS ? $medal->tiers()->value('threshold') : null;
        $condition = $lowest !== null ? $medal->conditionAt((int) $lowest) : $medal->parsedCondition();
        $users = ($condition !== null && $condition->metWithoutFacts()
            ? User::query()->where('role', UserRole::User->value)->whereNull('anonymized_at')
                ->where('id', '>', $this->afterUserId)->orderBy('id')->limit(self::BATCH)->pluck('id')
            : EngagementFact::query()->whereIn('signal', $medal->readsSignals())
                ->where('user_id', '>', $this->afterUserId)->distinct()->orderBy('user_id')->limit(self::BATCH)->pluck('user_id'))
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $now = CarbonImmutable::now();

        User::query()->whereKey($users)->where('role', UserRole::User->value)->whereNull('anonymized_at')->orderBy('id')->get()
            ->each(fn (User $user) => $medals->handle($user, $now, EngagementMedalAward::FROM_HISTORY, $medal->id));

        if (count($users) === self::BATCH) {
            // Still running: held past this batch for the next — while it is still the run asked for. One asked for since
            // goes on from the first member, and this one stops here.
            $ours = $this->run === '' || self::owning($this->medalId, function (): bool {
                $latest = Cache::get(self::RUN_KEY.$this->medalId);

                if ($latest !== null && $latest !== $this->run) {
                    return false;
                }

                Cache::put(self::RUN_KEY.$this->medalId, $this->run, self::RUN_HELD_FOR);

                return true;
            });

            if ($ours) {
                self::dispatch($this->medalId, (int) end($users), $this->run);
            }

            return;
        }

        $this->finish();
    }

    /** The run is over: the medal's own rule tells members of it again. */
    private function finish(): void
    {
        if ($this->run === '') {
            return;
        }

        self::owning($this->medalId, function (): void {
            if (Cache::get(self::RUN_KEY.$this->medalId) === $this->run) {
                Cache::forget(self::RUN_KEY.$this->medalId);
            }
        });
    }
}
