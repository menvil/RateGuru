<?php

use App\Models\EngagementProfile;
use App\Models\User;
use App\Queries\Engagement\EngagementLevelMembersQuery;
use Illuminate\Support\Facades\DB;

it('counts the members with XP at each level in one query, leaving out a profile with none', function () {
    foreach ([[3, 120], [1, 10], [3, 400], [1, 0], [7, 6000]] as [$level, $xp]) {
        EngagementProfile::query()->create(['user_id' => User::factory()->create()->id, 'xp' => $xp, 'level' => $level]);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();

    $counts = app(EngagementLevelMembersQuery::class)->byLevel();

    expect(DB::getQueryLog())->toHaveCount(1)
        // Lowest level first; the profile at 0 XP is no member with XP.
        ->and($counts)->toBe([1 => 1, 3 => 2, 7 => 1]);
});

it('counts nobody while no member has XP', function () {
    expect(app(EngagementLevelMembersQuery::class)->byLevel())->toBe([]);
});

it('leaves out an account that is no member now, though its profile keeps its XP', function () {
    EngagementProfile::query()->create(['user_id' => User::factory()->create()->id, 'xp' => 120, 'level' => 3]);
    EngagementProfile::query()->create(['user_id' => User::factory()->translator()->create()->id, 'xp' => 400, 'level' => 3]);
    EngagementProfile::query()->create(['user_id' => User::factory()->moderator()->create()->id, 'xp' => 90, 'level' => 2]);

    expect(app(EngagementLevelMembersQuery::class)->byLevel())->toBe([3 => 1]);
});
