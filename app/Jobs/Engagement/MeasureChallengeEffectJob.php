<?php

namespace App\Jobs\Engagement;

use App\Models\EngagementChallenge;
use App\Queries\Engagement\ChallengeReportQuery;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * A challenge's effect against its control group, measured in the background
 * (docs/admin/engagement.md, "Challenges"): it reads the facts of each member
 * sampled, too much for an editor's request. What was measured is kept until
 * it is measured again, and a challenge is measured once at a time.
 */
final class MeasureChallengeEffectJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** How long an effect measured stands before the editor, opened, asks for it again. */
    public const int STANDS_FOR = 600;

    /** How long an effect measured is kept: shown while the next is measured. */
    private const int KEPT_FOR = 86400;

    private const string KEY = 'engagement.challenge_effect.';

    /** Inside the Redis queue's retry window, like every class the application queues: two counts of the challenge's members. */
    public int $timeout = 80;

    public int $uniqueFor = self::STANDS_FOR;

    public function __construct(public readonly int $challengeId) {}

    public function uniqueId(): string
    {
        return (string) $this->challengeId;
    }

    /**
     * Its effect as last measured — asked for again in the background once it is older than STANDS_FOR — or null until
     * it first is.
     *
     * @return array{shown: float|null, control: float|null, measured: array{shown: int, control: int}, measured_at: string}|null
     */
    public static function latest(EngagementChallenge $challenge, CarbonImmutable $now): ?array
    {
        $known = self::known((int) $challenge->id);

        if ($known !== null && CarbonImmutable::parse($known['measured_at'])->gt($now->subSeconds(self::STANDS_FOR))) {
            return $known;
        }

        self::dispatch((int) $challenge->id);

        // A queue that runs a job at once has measured it already.
        return self::known((int) $challenge->id) ?? $known;
    }

    public function handle(ChallengeReportQuery $report): void
    {
        $challenge = EngagementChallenge::query()->find($this->challengeId);

        if ($challenge === null || $challenge->control === 0) {
            return;
        }

        $now = CarbonImmutable::now();
        Cache::put(self::KEY.$challenge->id, [...$report->measureEffect($challenge, $now), 'measured_at' => $now->utc()->toIso8601String()], self::KEPT_FOR);
    }

    /** @return array{shown: float|null, control: float|null, measured: array{shown: int, control: int}, measured_at: string}|null */
    private static function known(int $challengeId): ?array
    {
        $known = Cache::get(self::KEY.$challengeId);

        return is_array($known) && is_string($known['measured_at'] ?? null) ? $known : null;
    }
}
