<?php

namespace App\Actions\Engagement;

use App\Actions\Engagement\Concerns\LocksEngagementAdministrator;
use App\Exceptions\Engagement\CannotManageEngagementException;
use App\Models\EngagementChallenge;
use App\Models\EngagementChallengeCode;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * A challenge's prize codes loaded ahead (docs/admin/engagement.md,
 * "Challenges"): one a line — a gift card's code, or a link — each given to
 * one member as an administrator gives their prize, the oldest first. A code
 * loaded already, here or on another challenge, is passed over: no code is
 * ever given twice.
 */
final class AddChallengeCodesAction
{
    use LocksEngagementAdministrator;

    /** The most codes one load takes. */
    public const int MOST_AT_ONCE = 5000;

    /** How many codes go in one write. */
    private const int AT_A_TIME = 500;

    /** @return int how many codes were added — those loaded already passed over */
    public function handle(User $admin, EngagementChallenge $challenge, string $text): int
    {
        $codes = array_values(array_unique(array_filter(array_map(trim(...), preg_split('/\R/u', $text) ?: []), fn (string $code): bool => $code !== '')));

        if ($codes === []) {
            throw CannotManageEngagementException::because('Paste the codes, one a line.');
        }

        if (count($codes) > self::MOST_AT_ONCE) {
            throw CannotManageEngagementException::because('Load at most '.number_format(self::MOST_AT_ONCE).' codes at once.');
        }

        foreach ($codes as $code) {
            if (mb_strlen($code) > EngagementChallengeCode::MOST_LENGTH) {
                throw CannotManageEngagementException::because('A code or link is at most '.EngagementChallengeCode::MOST_LENGTH.' characters.');
            }
        }

        return DB::transaction(function () use ($admin, $challenge, $codes): int {
            $this->lockAdministrator($admin);

            // The challenge held while its codes are loaded, as giving a prize holds it: a code loaded here and the same
            // one typed for a prize meanwhile are taken in turn, the second found loaded already.
            $current = EngagementChallenge::query()->whereKey($challenge->id)->lockForUpdate()->first();

            if ($current === null || $current->prizes <= 0) {
                throw CannotManageEngagementException::because('This challenge is no longer there, or has no prize to give codes for.');
            }

            $now = CarbonImmutable::now()->utc();
            $added = 0;

            // Encrypted and written a few hundred at a time; one loaded already is passed over by its fingerprint — under
            // the key now by the write itself, and under a key before it by a look first.
            foreach (array_chunk($codes, self::AT_A_TIME) as $chunk) {
                $chunk = self::unknown($chunk);

                if ($chunk === []) {
                    continue;
                }

                $added += EngagementChallengeCode::query()->insertOrIgnore(array_map(fn (string $code): array => [
                    'challenge_id' => $challenge->id,
                    'code' => Crypt::encryptString($code),
                    'fingerprint' => EngagementChallengeCode::fingerprint($code),
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $chunk));
            }

            return $added;
        });
    }

    /**
     * The codes of a few hundred no code was loaded or given as under a key before the one now.
     *
     * @param  list<string>  $codes
     * @return list<string>
     */
    private static function unknown(array $codes): array
    {
        $before = array_map(fn (string $code): array => array_values(array_diff(EngagementChallengeCode::fingerprints($code), [EngagementChallengeCode::fingerprint($code)])), $codes);
        $all = array_merge(...$before);

        if ($all === []) {
            return $codes;
        }

        $known = array_flip(EngagementChallengeCode::query()->whereIn('fingerprint', $all)->pluck('fingerprint')->all());

        return array_values(array_filter($codes, fn (string $code, int $index): bool => array_intersect_key(array_flip($before[$index]), $known) === [], ARRAY_FILTER_USE_BOTH));
    }
}
