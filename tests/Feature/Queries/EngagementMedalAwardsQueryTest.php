<?php

use App\Models\EngagementMedal;
use App\Models\EngagementMedalAward;
use App\Models\User;
use App\Queries\Engagement\EngagementMedalAwardsQuery;
use Illuminate\Support\Facades\DB;

/** A medal award row as given, tier and period as the engine names them. */
function medalAward(User $member, EngagementMedal $medal, int $tier = 0, string $period = '', bool $revoked = false): void
{
    EngagementMedalAward::query()->create([
        'user_id' => $member->id, 'medal_id' => $medal->id, 'tier' => $tier, 'period' => $period, 'source' => EngagementMedalAward::BY_RULE,
        'awarded_at' => now(), 'revoked_at' => $revoked ? now() : null,
    ]);
}

it('counts the members who have each medal and each tier, in one read each, a medal taken back not had', function () {
    $voter = EngagementMedal::query()->where('key', 'voter')->sole();
    $once = EngagementMedal::query()->where('key', 'game-on')->sole();
    [$first, $second, $third] = User::factory()->count(3)->create()->all();

    medalAward($first, $voter, 1);
    medalAward($first, $voter, 2);
    medalAward($second, $voter, 1);
    medalAward($third, $voter, 1, revoked: true);
    medalAward($first, $once);

    DB::flushQueryLog();
    DB::enableQueryLog();

    $byMedal = app(EngagementMedalAwardsQuery::class)->membersByMedal();

    expect(DB::getQueryLog())->toHaveCount(1)
        ->and($byMedal)->toEqualCanonicalizing([$voter->id => 2, $once->id => 1])
        ->and(app(EngagementMedalAwardsQuery::class)->membersByTier($voter->id))->toBe([1 => 2, 2 => 1]);
});
